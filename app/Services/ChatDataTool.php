<?php

namespace App\Services;

use App\Models\Book;
use App\Models\ChatGroup;
use App\Models\ChatMessage;
use App\Models\ChatToolRun;
use App\Models\Contact;
use App\Models\Darklog;
use App\Models\Diagram;
use App\Models\Event;
use App\Models\Fact;
use App\Models\FilerFile;
use App\Models\LedgerTransaction;
use App\Models\LoreEntry;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\Thing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

class ChatDataTool
{
    public const SOURCES = ['tasks', 'projects', 'books', 'lightbooks', 'events', 'lore', 'darklogs', 'equip', 'files', 'diagrams', 'facts', 'contacts', 'plans', 'ledger'];

    private const MODELS = ['tasks' => Task::class, 'projects' => Project::class, 'books' => Book::class, 'lightbooks' => Book::class, 'events' => Event::class, 'lore' => LoreEntry::class, 'darklogs' => Darklog::class, 'equip' => Thing::class, 'files' => FilerFile::class, 'diagrams' => Diagram::class, 'facts' => Fact::class, 'contacts' => Contact::class, 'plans' => PlanItem::class, 'ledger' => LedgerTransaction::class];

    private const TYPES = ['tasks' => 'task', 'projects' => 'project', 'books' => 'book', 'lightbooks' => 'book', 'events' => 'event', 'lore' => 'lore', 'darklogs' => 'darklog', 'files' => 'file', 'facts' => 'fact', 'contacts' => 'contact', 'plans' => 'plan_item'];

    public function definitions(array $sources): array
    {
        $sources = array_values(array_intersect(self::SOURCES, $sources));
        if (! $sources) {
            return [];
        }
        $source = ['type' => 'string', 'enum' => $sources];

        return [
            ['type' => 'function', 'function' => ['name' => 'zuratax_search', 'description' => 'Search or list internal Zuratax records in one allowed source. Scope and project are fixed by the chat group. Empty query lists recent records. Follow next_page even when a page is empty. Results are not exhaustive totals. No writes.', 'parameters' => ['type' => 'object', 'properties' => ['source' => $source, 'query' => ['type' => 'string'], 'page' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['source'], 'additionalProperties' => false]]],
            ['type' => 'function', 'function' => ['name' => 'zuratax_read', 'description' => 'Read a record found by zuratax_search. Use returned IDs, never guess. Books return page IDs; pass page_id to read page blocks. Follow next_offset for long documents. Files expose metadata only, not binary contents. No writes or sensitive-secret reveal.', 'parameters' => ['type' => 'object', 'properties' => ['source' => $source, 'id' => ['type' => 'string'], 'page_id' => ['type' => 'string'], 'offset' => ['type' => 'integer', 'minimum' => 0]], 'required' => ['source', 'id'], 'additionalProperties' => false]]],
        ];
    }

    public function execute(string $name, array $arguments, ChatMessage $reply): array
    {
        if (! in_array($name, ['zuratax_search', 'zuratax_read'], true)) {
            throw new RuntimeException('Неизвестный инструмент чтения.');
        }
        $fresh = $reply->fresh();
        if (! $fresh || ! in_array($fresh->status, ChatMessage::ACTIVE, true)) {
            throw new RuntimeException('Ответ остановлен.');
        }
        $group = $fresh->topic->group->fresh(['user', 'scope', 'project']);
        $context = app(ChatToolRegistry::class)->context($group->user, $group->scope, $group);
        $data = Validator::make($arguments, [
            'source' => ['required', Rule::in(array_intersect(self::SOURCES, $context['sources']))],
            'query' => ['sometimes', 'string', 'max:200'], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'id' => [$name === 'zuratax_read' ? 'required' : 'sometimes', 'ulid'],
            'page_id' => ['sometimes', 'ulid'], 'offset' => ['sometimes', 'integer', 'min:0', 'max:2000000'],
        ])->validate();
        $source = $data['source'];
        $run = ChatToolRun::create(['chat_message_id' => $reply->id, 'user_message_id' => $reply->reply_to, 'method' => $name === 'zuratax_read' ? 'ZTREAD' : 'ZTSEARCH', 'url' => $source.': '.($data['id'] ?? $data['query'] ?? ''), 'status' => 'running']);
        try {
            $query = $this->query($group, $source);
            if ($name === 'zuratax_read') {
                $record = $query->find($data['id']);
                if (! $record || ! $this->visible($group, $source, $record)) {
                    throw new RuntimeException('Запись не найдена или недоступна в этой группе.');
                }
                $document = $this->document($source, $record, $data['page_id'] ?? null);
                $text = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
                $offset = $data['offset'] ?? 0;
                $chunk = mb_substr($text, $offset, 3000);
                $next = $offset + mb_strlen($chunk);
                $result = [...$this->describe($source, $record), 'document' => $chunk, 'offset' => $offset, 'next_offset' => $next < mb_strlen($text) ? $next : null];
            } else {
                $this->filter($query, $source, trim($data['query'] ?? ''));
                $page = $data['page'] ?? 1;
                $rows = $query->orderByDesc('updated_at')->orderByDesc('id')->offset(($page - 1) * 10)->limit(11)->get();
                $result = ['results' => $rows->take(10)->filter(fn ($row) => $this->visible($group, $source, $row))->map(fn ($row) => $this->describe($source, $row))->values()->all(), 'page' => $page, 'next_page' => $rows->count() > 10 ? $page + 1 : null];
            }
            $result['notice'] = $name === 'zuratax_read' ? 'Прочитан фрагмент записи.' : ($result['results'] ? 'Показаны доступные записи.' : ($result['next_page'] ? 'На этой странице доступных совпадений нет. Есть следующая страница.' : 'Доступных совпадений не найдено.'));
            $run->update(['status' => 'completed', 'result' => $result]);

            return $result;
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'result' => ['error' => 'Запись недоступна или чтение не удалось.']]);
            throw $e;
        }
    }

    private function query(ChatGroup $group, string $source): Builder
    {
        $user = $group->user;
        $scope = $group->scope;
        $access = app(ContractorAccessService::class);
        $query = self::MODELS[$source]::query()->where('scope_id', $scope->id);
        $query = match ($source) {
            'tasks' => $access->constrainTasks($query, $user, $scope),
            'projects' => $access->constrainProjects($query, $user, $scope),
            'books', 'lightbooks' => $access->constrainBooks($query, $user, $scope)->where('kind', $source === 'lightbooks' ? 'lightbook' : 'book'),
            'facts', 'contacts' => app(PrivateRecordAccessService::class)->query(self::MODELS[$source], $user, $scope),
            'darklogs' => app(DarklogLinkService::class)->visibleDarklogs($user, $scope),
            'plans' => app(PlanItemService::class)->visible($user, $scope),
            'diagrams' => app(DiagramAccessService::class)->visible($user, $scope),
            'equip' => app(EquipAccessService::class)->constrain($query, $user, $scope),
            default => $query,
        };
        if ($source === 'ledger') {
            $accounts = app(LedgerAccessService::class)->accounts($user, $scope)->when($group->project_id, fn ($q) => $q->where('project_id', $group->project_id))->select('id');
            $query->where(fn ($q) => $q->whereIn('account_id', clone $accounts)->orWhereIn('target_account_id', clone $accounts));
        } elseif ($group->project_id) {
            if ($source === 'equip') {
                $query->whereRaw('1 = 0'); // Equipment has no native project ownership.
            } elseif ($source === 'files') {
                $query->whereHas('attachments', fn ($q) => $q->where('subject_type', 'project')->where('subject_id', $group->project_id));
            } else {
                $query->where($source === 'projects' ? 'id' : 'project_id', $group->project_id);
            }
        }
        if ($source === 'files') {
            $query->where('container', 'files');
        }

        return $query;
    }

    private function visible(ChatGroup $group, string $source, Model $record): bool
    {
        $projectId = $source === 'projects' ? $record->id : $record->project_id;
        if ($projectId && $group->scope->owner_id !== $group->user_id) {
            $ability = ChatToolRegistry::SOURCES[$source]['ability'];
            $membership = ProjectMember::where('project_id', $projectId)->where('user_id', $group->user_id)->first();
            if ($membership && (! $membership->is_active || array_intersect(['*', $ability], $membership->permissions['deny'] ?? []))) {
                return false;
            }
        }
        if ($source === 'plans' && ! app(ContractorAccessService::class)->allows($group->user, $group->scope, 'task.view')) {
            return false;
        }
        if ($source === 'ledger') {
            return app(LedgerAccessService::class)->transaction($group->user, $group->scope, $record);
        }
        if (in_array($source, ['diagrams', 'equip', 'plans'], true)) {
            return true; // Their native access services already constrained the query.
        }

        return app(DarklogLinkService::class)->canView($group->user, $group->scope, $record);
    }

    private function filter(Builder $query, string $source, string $term): void
    {
        if ($term === '') {
            return;
        }
        $fields = match ($source) {
            'tasks' => ['title', 'task_key', 'description', 'result'], 'projects' => ['title', 'key', 'description'],
            'equip' => ['name', 'inventory_number', 'serial_number', 'description'], 'files' => ['name', 'description'],
            'facts' => ['label', 'context'], 'contacts' => ['name', 'company', 'nickname'], 'lore' => ['code'],
            'events' => ['title', 'content'], 'ledger' => ['title', 'note_md'], default => ['title', 'description'],
        };
        $query->where(function ($q) use ($fields, $term, $source): void {
            foreach ($fields as $field) {
                $q->orWhere($field, 'like', '%'.$term.'%');
            }
            if ($source === 'lore') {
                $q->orWhereHas('revisions', fn ($r) => $r->where('title', 'like', '%'.$term.'%')->orWhere('content', 'like', '%'.$term.'%'));
            }
            if (in_array($source, ['books', 'lightbooks'], true)) {
                $q->orWhereHas('pages.groups.masterBlock', fn ($b) => $b->where('content', 'like', '%'.$term.'%'));
            }
        });
    }

    private function describe(string $source, Model $record): array
    {
        $href = match ($source) {
            'lightbooks' => '/content/lightbooks/'.$record->id,
            'diagrams' => '/content/diagrams/'.$record->scope_id.'/'.$record->id,
            'files' => '/content/files?file='.$record->id,
            'equip' => '/equip?item='.$record->id,
            'ledger' => '/ledger/'.$record->scope_id.'/'.$record->id,
            default => app(DarklogLinkService::class)->describe(self::TYPES[$source], $record)['href'],
        };
        $title = $record->title ?? $record->name ?? $record->label ?? $record->code ?? 'Запись';
        if ($source === 'lore') {
            $title = app(DarklogLinkService::class)->describe('lore', $record)['title'];
        }

        return ['source' => $source, 'id' => $record->id, 'title' => mb_substr($title, 0, 200), 'href' => $href, 'status' => $record->status, 'updated_at' => $record->updated_at?->toISOString()];
    }

    private function document(string $source, Model $record, ?string $pageId): array
    {
        if (in_array($source, ['books', 'lightbooks'], true)) {
            if (! $pageId && $source === 'lightbooks') {
                $pageId = $record->page?->id;
            }
            if (! $pageId) {
                return [...$record->only(['title', 'description']), 'pages' => $record->pages()->orderBy('sort_order')->limit(200)->get(['id', 'title', 'parent_id'])->toArray(), 'note' => 'Первые 200 страниц. Для чтения укажи page_id.'];
            }
            $page = $record->pages()->find($pageId);
            if (! $page) {
                throw new RuntimeException('Страница не найдена в выбранной книге.');
            }

            return ['title' => $page->title, 'blocks' => $page->groups()->with('masterBlock')->orderBy('sort_order')->limit(200)->get()->map(fn ($g) => ['type' => $g->type, 'title' => $g->masterBlock?->title, 'content' => $g->masterBlock?->content])->all(), 'note' => 'Только текст первых 200 блоков. Вложения и embed не раскрываются автоматически.'];
        }
        if ($source === 'lore') {
            return $record->revisions()->where('effective_from', '<=', now())->latest('effective_from')->latest('version')->first()?->only(['title', 'content', 'status', 'version', 'effective_from']) ?? ['notice' => 'Нет действующей редакции.'];
        }
        $fields = match ($source) {
            'tasks' => ['task_key', 'title', 'description', 'result', 'status', 'priority', 'due_at', 'completed_at', 'assignee_id'],
            'projects' => ['key', 'title', 'description', 'result', 'status'],
            'events' => ['title', 'content', 'location', 'starts_at', 'ends_at', 'occurred_at', 'status'],
            'darklogs' => ['title', 'description', 'impact', 'workaround', 'resolution', 'status', 'severity'],
            'plans' => ['title', 'description', 'month', 'expected_result', 'actual_result', 'completed_at'],
            'equip' => ['name', 'manufacturer', 'model', 'serial_number', 'inventory_number', 'description', 'condition', 'suitability', 'characteristics', 'registration_basis'],
            'files' => ['name', 'description', 'mime', 'size'],
            'diagrams' => ['title', 'description', 'xml'],
            'facts' => $record->is_sensitive ? ['label', 'context', 'is_sensitive'] : ['label', 'value', 'format', 'context'],
            'contacts' => ['name', 'company', 'role', 'phone', 'email', 'note_md'],
            'ledger' => ['title', 'kind', 'status', 'occurred_on', 'amount_minor', 'currency', 'note_md'],
        };

        return $record->only($fields);
    }
}
