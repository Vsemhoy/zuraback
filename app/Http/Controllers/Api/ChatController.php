<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveChatGroupRequest;
use App\Http\Requests\Api\SaveChatTopicRequest;
use App\Http\Requests\Api\SendChatMessageRequest;
use App\Jobs\GenerateChatReply;
use App\Models\ChatGroup;
use App\Models\ChatMessage;
use App\Models\ChatTopic;
use App\Models\Project;
use App\Models\Scope;
use App\Services\ChatAccessService;
use App\Services\ChatDataTool;
use App\Services\ChatToolRegistry;
use App\Services\ContractorAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends Controller
{
    public function __construct(private readonly ChatAccessService $access, private readonly ContractorAccessService $contractors) {}

    private function actor(Request $request, Scope $scope): void
    {
        abort_unless($this->access->member($request->user(), $scope), 403);
        abort_if($request->hasSession() && $request->session()->get('contractor.actor_id'), 403, 'Откройте личный чат от своего имени.');
    }

    private function group(Request $request, Scope $scope, ChatGroup $group): void
    {
        $this->actor($request, $scope);
        abort_unless($this->access->group($request->user(), $scope, $group), 404);
    }

    private function topic(Request $request, Scope $scope, ChatTopic $topic): void
    {
        $this->group($request, $scope, $topic->group);
    }

    private function recover(ChatTopic $topic): void
    {
        $topic->messages()->whereIn('status', ChatMessage::ACTIVE)
            ->where('updated_at', '<', now()->subMinutes(16))
            ->update(['status' => 'failed', 'error' => 'Ожидание обработчика истекло. Повторите запрос.']);
    }

    private function idle(ChatTopic $topic): void
    {
        $this->recover($topic);
        abort_if($topic->messages()->whereIn('status', ChatMessage::ACTIVE)->exists(), 409, 'Дождитесь ответа или остановите генерацию.');
    }

    private function validateProject(Request $request, Scope $scope, ?string $id): void
    {
        if ($id === null) {
            return;
        }
        $project = Project::find($id);
        abort_unless($project && $this->access->project($request->user(), $scope, $project), 404);
    }

    public function options(Request $request, Scope $scope): JsonResponse
    {
        $this->actor($request, $scope);
        ChatGroup::firstOrCreate(['scope_id' => $scope->id, 'user_id' => $request->user()->id, 'is_inbox' => true], ['title' => 'Без группы', 'web_enabled' => true]);
        $groups = ChatGroup::where('scope_id', $scope->id)->where('user_id', $request->user()->id)
            ->with('project')->withCount('topics')->orderByDesc('is_inbox')->orderBy('title')->get()
            ->filter(fn (ChatGroup $group) => $this->access->group($request->user(), $scope, $group))->values();
        $projects = $this->contractors->constrainProjects($scope->projects()->getQuery(), $request->user(), $scope)->get()
            ->filter(fn ($project) => $this->access->project($request->user(), $scope, $project))->map->only(['id', 'title'])->values();

        return response()->json(['data' => ['groups' => $groups, 'projects' => $projects,
            'sources' => array_intersect_key(ChatToolRegistry::SOURCES, array_flip(ChatDataTool::SOURCES)), 'model' => config('chat.model'),
            'search_configured' => (bool) config('chat.search_api_key') && (bool) config('chat.search_base_url'),
            'assistant' => Arr::only(config('assistant'), ['slug', 'name', 'chat_title', 'position', 'description', 'avatar', 'greeting', 'memory_enabled']),
            'configured' => (bool) config('chat.api_key'), 'tools_enabled' => $groups->contains(fn ($group) => ! empty($group->http_rules)),
            'context_tokens' => config('chat.context_tokens')]]);
    }

    public function storeGroup(SaveChatGroupRequest $request, Scope $scope): JsonResponse
    {
        $this->actor($request, $scope);
        abort_if(ChatGroup::where('scope_id', $scope->id)->where('user_id', $request->user()->id)->count() >= 100, 422, 'Достигнут предел 100 групп.');
        $data = $request->safe()->except('revision');
        $this->validateProject($request, $scope, $data['project_id'] ?? null);

        return response()->json(['data' => ChatGroup::create([...$data, 'scope_id' => $scope->id, 'user_id' => $request->user()->id])], 201);
    }

    public function updateGroup(SaveChatGroupRequest $request, Scope $scope, ChatGroup $chatGroup): JsonResponse
    {
        $this->group($request, $scope, $chatGroup);
        $data = $request->validated();
        abort_if($chatGroup->is_inbox && array_diff(array_keys($data), ['revision', 'web_enabled', 'bo_enabled']), 422, 'В разделе без группы можно менять интернет и режим помощника.');
        if (array_key_exists('project_id', $data)) {
            $this->validateProject($request, $scope, $data['project_id']);
        }
        $group = DB::transaction(function () use ($chatGroup, $data): ChatGroup {
            $locked = ChatGroup::whereKey($chatGroup->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->revision === $data['revision'], 409, 'Группа изменилась. Обновите страницу.');
            abort_if(ChatMessage::whereIn('chat_topic_id', $locked->topics()->select('id'))->whereIn('status', ChatMessage::ACTIVE)->exists(), 409, 'Сначала остановите ответы в этой группе.');
            // Existing history stays visible, but old context cannot bypass tightened source restrictions.
            if (array_key_exists('project_id', $data) && $data['project_id'] !== $locked->project_id
                || array_key_exists('sources', $data) && $data['sources'] !== $locked->sources
                || array_key_exists('http_rules', $data) && $data['http_rules'] !== $locked->http_rules
                || array_key_exists('web_enabled', $data) && $data['web_enabled'] !== $locked->web_enabled) {
                foreach ($locked->topics()->get() as $topic) {
                    $topic->update(['context_start_id' => (int) $topic->messages()->max('id') + 1]);
                }
            }
            $locked->update([...$data, 'revision' => $locked->revision + 1]);

            return $locked;
        });

        return response()->json(['data' => $group]);
    }

    public function topics(Request $request, Scope $scope): JsonResponse
    {
        $this->actor($request, $scope);
        $groups = ChatGroup::where('scope_id', $scope->id)->where('user_id', $request->user()->id)->with('project')->get()
            ->filter(fn ($group) => $this->access->group($request->user(), $scope, $group))->pluck('id');
        $query = ChatTopic::whereIn('chat_group_id', $groups)->where('is_archived', $request->boolean('archived'));
        if ($request->filled('group_id')) {
            $query->where('chat_group_id', $request->string('group_id')->toString());
        }

        return response()->json($query->orderByDesc('updated_at')->orderByDesc('id')->paginate(30));
    }

    public function storeTopic(SaveChatTopicRequest $request, Scope $scope, ChatGroup $chatGroup): JsonResponse
    {
        $this->group($request, $scope, $chatGroup);

        return response()->json(['data' => $chatGroup->topics()->create(['title' => $request->validated('title'), 'model' => config('chat.model')])], 201);
    }

    public function updateTopic(SaveChatTopicRequest $request, Scope $scope, ChatTopic $chatTopic): JsonResponse
    {
        $this->topic($request, $scope, $chatTopic);
        $data = $request->validated();
        if (isset($data['chat_group_id'])) {
            $target = ChatGroup::findOrFail($data['chat_group_id']);
            $this->group($request, $scope, $target);
        }
        $topic = DB::transaction(function () use ($request, $scope, $chatTopic, $data): ChatTopic {
            // All mutations lock groups before topics, including message creation.
            ChatGroup::whereIn('id', array_unique([$chatTopic->chat_group_id, $data['chat_group_id'] ?? $chatTopic->chat_group_id]))->orderBy('id')->lockForUpdate()->get();
            $locked = ChatTopic::whereKey($chatTopic->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->chat_group_id === $chatTopic->chat_group_id, 409, 'Топик перемещён. Обновите страницу.');
            $this->topic($request, $scope, $locked);
            if (isset($data['chat_group_id'])) {
                $this->group($request, $scope, ChatGroup::findOrFail($data['chat_group_id']));
            }
            $this->idle($locked);
            if (isset($data['chat_group_id']) && $data['chat_group_id'] !== $locked->chat_group_id) {
                $data['context_start_id'] = (int) $locked->messages()->max('id') + 1;
            }
            $locked->update($data);

            return $locked;
        });

        return response()->json(['data' => $topic]);
    }

    public function destroyTopic(Request $request, Scope $scope, ChatTopic $chatTopic): JsonResponse
    {
        $this->topic($request, $scope, $chatTopic);
        DB::transaction(function () use ($request, $scope, $chatTopic): void {
            ChatGroup::whereKey($chatTopic->chat_group_id)->lockForUpdate()->firstOrFail();
            $locked = ChatTopic::whereKey($chatTopic->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->chat_group_id === $chatTopic->chat_group_id, 409);
            $this->topic($request, $scope, $locked);
            $this->idle($locked);
            $locked->delete();
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function show(Request $request, Scope $scope, ChatTopic $chatTopic): JsonResponse
    {
        $this->topic($request, $scope, $chatTopic);
        $this->recover($chatTopic);
        $query = $chatTopic->messages()->with('toolRuns');
        if ($request->integer('before') > 0) {
            $query->where('id', '<', $request->integer('before'));
        }
        $rows = $query->orderByDesc('id')->limit(51)->get();

        return response()->json(['data' => ['topic' => $chatTopic, 'messages' => $rows->take(50)->reverse()->values(),
            'has_more' => $rows->count() > 50,
            'summary' => $chatTopic->summaries()->where('through_message_id', '>=', $chatTopic->context_start_id)->latest('id')->first()]]);
    }

    public function send(SendChatMessageRequest $request, Scope $scope, ChatTopic $chatTopic): JsonResponse
    {
        $this->topic($request, $scope, $chatTopic);
        abort_unless(config('chat.api_key'), 503, 'На сервере не настроен ключ модели.');
        $reply = DB::transaction(function () use ($request, $scope, $chatTopic): ChatMessage {
            ChatGroup::whereKey($chatTopic->chat_group_id)->lockForUpdate()->firstOrFail();
            $topic = ChatTopic::whereKey($chatTopic->id)->lockForUpdate()->firstOrFail();
            abort_unless($topic->chat_group_id === $chatTopic->chat_group_id, 409, 'Топик перемещён. Обновите страницу.');
            $this->topic($request, $scope, $topic);
            $existing = $topic->messages()->where('client_id', $request->validated('client_id'))->first();
            if ($existing) {
                abort_unless($existing->content === $request->validated('content'), 409, 'Этот запрос уже использован для другого сообщения.');

                return $topic->messages()->where('reply_to', $existing->id)->latest('id')->firstOrFail();
            }
            abort_if($topic->is_archived, 422, 'Сначала верните топик из архива.');
            $this->idle($topic);
            $userMessage = $topic->messages()->create(['role' => 'user', 'content' => $request->validated('content'), 'client_id' => $request->validated('client_id')]);
            if ($topic->title === 'Новый диалог') {
                $topic->update(['title' => mb_substr($userMessage->content, 0, 100)]);
            }
            $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued', 'reply_to' => $userMessage->id]);
            $topic->touch();
            GenerateChatReply::dispatch($reply->id);

            return $reply;
        });

        return response()->json(['data' => $reply], 202);
    }

    public function stop(Request $request, Scope $scope, ChatTopic $chatTopic): JsonResponse
    {
        $this->topic($request, $scope, $chatTopic);
        $chatTopic->messages()->whereIn('status', ChatMessage::ACTIVE)->update(['status' => 'cancelled']);

        return response()->json(['data' => ['stopped' => true]]);
    }

    public function retry(Request $request, Scope $scope, ChatTopic $chatTopic): JsonResponse
    {
        $this->topic($request, $scope, $chatTopic);
        abort_unless(config('chat.api_key'), 503, 'На сервере не настроен ключ модели.');
        $reply = DB::transaction(function () use ($request, $scope, $chatTopic): ChatMessage {
            ChatGroup::whereKey($chatTopic->chat_group_id)->lockForUpdate()->firstOrFail();
            $topic = ChatTopic::whereKey($chatTopic->id)->lockForUpdate()->firstOrFail();
            abort_unless($topic->chat_group_id === $chatTopic->chat_group_id, 409);
            $this->topic($request, $scope, $topic);
            abort_if($topic->is_archived, 422);
            $this->idle($topic);
            $last = $topic->messages()->latest('id')->first();
            abort_unless($last && $last->id >= $topic->context_start_id && $last->role === 'assistant' && in_array($last->status, ['failed', 'cancelled'], true), 422, 'Нет ответа для повтора.');
            $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued', 'reply_to' => $last->reply_to]);
            GenerateChatReply::dispatch($reply->id);

            return $reply;
        });

        return response()->json(['data' => $reply], 202);
    }

    public function stream(Request $request, Scope $scope, ChatTopic $chatTopic, ChatMessage $chatMessage): StreamedResponse
    {
        $this->topic($request, $scope, $chatTopic);
        abort_unless($chatMessage->chat_topic_id === $chatTopic->id && $chatMessage->role === 'assistant', 404);
        $request->session()->save();

        return response()->stream(function () use ($request, $scope, $chatTopic, $chatMessage): void {
            $end = microtime(true) + 20;
            $previous = null;
            do {
                $freshTopic = $chatTopic->fresh('group.project');
                $actor = $request->user()->fresh();
                $freshScope = $scope->fresh();
                if (! $freshTopic || ! $actor || ! $freshScope || ! $this->access->topic($actor, $freshScope, $freshTopic)) {
                    echo "event: denied\ndata: {}\n\n";
                    break;
                }
                $fresh = $chatMessage->fresh('toolRuns');
                $json = json_encode($fresh);
                if ($json !== $previous) {
                    echo 'data: '.$json."\n\n";
                    $previous = $json;
                } else {
                    echo ": keepalive\n\n";
                }
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
                if (! $fresh || ! in_array($fresh->status, ChatMessage::ACTIVE, true) || connection_aborted()) {
                    break;
                }
                usleep(500000);
            } while (microtime(true) < $end);
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-store, private', 'X-Accel-Buffering' => 'no']);
    }
}
