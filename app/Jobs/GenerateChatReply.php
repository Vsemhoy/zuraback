<?php

namespace App\Jobs;

use App\Models\ChatMessage;
use App\Services\ChatAccessService;
use App\Services\ChatContextService;
use App\Services\ChatDataTool;
use App\Services\ChatHttpTool;
use App\Services\ChatModelClient;
use App\Services\ChatToolRegistry;
use App\Services\ChatVisibleText;
use App\Services\ChatWebTool;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class GenerateChatReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public function __construct(public int $messageId)
    {
        $this->onConnection('chat')->onQueue('chat');
    }

    public function handle(ChatModelClient $client, ChatContextService $context, ChatAccessService $access, ChatToolRegistry $tools, ChatHttpTool $http): void
    {
        if (! ChatMessage::whereKey($this->messageId)->where('status', 'queued')->update(['status' => 'running', 'heartbeat_at' => now()])) {
            return;
        }
        $message = ChatMessage::with('topic.group.user', 'topic.group.scope', 'topic.group.project')->findOrFail($this->messageId);
        $topic = $message->topic;
        $group = $topic->group;
        $lastCheck = 0.0;
        $checkpoint = function (string $status) use ($message, $group, $access, &$lastCheck): void {
            if (microtime(true) - $lastCheck < 0.5) {
                return;
            }
            $lastCheck = microtime(true);
            $fresh = $message->fresh();
            if (! $fresh || ! in_array($fresh->status, ChatMessage::ACTIVE, true)) {
                throw new RuntimeException('Ответ остановлен.');
            }
            $group->refresh()->load('user', 'scope', 'project');
            if (! $group->user || ! $group->scope || ! $access->group($group->user, $group->scope, $group)) {
                throw new RuntimeException('Доступ к разговору изменился.');
            }
            ChatMessage::whereKey($message->id)->whereIn('status', ChatMessage::ACTIVE)
                ->update(['status' => $status, 'heartbeat_at' => now()]);
        };
        try {
            $checkpoint('running');
            $tools->context($group->user, $group->scope, $group);
            $messages = $context->build($topic, $message->id, $checkpoint);
            $content = '';
            $lastFlush = 0.0;
            $toolCount = 0;
            for ($round = 0; $round < 4; $round++) {
                $roundContent = '';
                if ($context->estimate($messages) > (int) config('chat.context_tokens') - (int) config('chat.output_tokens') - 4096) {
                    throw new RuntimeException('Результаты инструментов не помещаются в контекст. Сузьте запрос.');
                }
                $usage = $client->stream($messages, $topic->model, (int) config('chat.output_tokens'),
                    function (string $delta) use (&$content, &$roundContent, &$lastFlush, $message, $checkpoint): void {
                        $roundContent .= $delta;
                        $content .= $delta;
                        if (strlen($content) > 100000) {
                            throw new RuntimeException('Превышен размер ответа.');
                        }
                        $checkpoint('running');
                        if (microtime(true) - $lastFlush >= 0.25) {
                            ChatMessage::whereKey($message->id)->whereIn('status', ChatMessage::ACTIVE)->update(['content' => ChatVisibleText::filter($content)['text'], 'heartbeat_at' => now()]);
                            $lastFlush = microtime(true);
                        }
                    }, $toolCount < 3 ? $tools->definitions($group) : []);
                if (ChatVisibleText::filter($roundContent, true)['invalid']) {
                    throw new RuntimeException('Модель прислала вызов инструмента как текст. Он не выполнен. Повторите запрос.');
                }
                $calls = $usage['tool_calls'] ?? [];
                unset($usage['tool_calls']);
                if (! $calls) {
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $roundContent ?: null, 'tool_calls' => $calls];
                foreach ($calls as $call) {
                    if (++$toolCount > 3 || $round === 3) {
                        throw new RuntimeException('Достигнут лимит 3 вызовов инструментов на ответ.');
                    }
                    $lastCheck = 0;
                    $checkpoint('running');
                    $tools->context($group->user, $group->scope, $group);
                    if (! in_array($call['function']['name'] ?? '', ['http_request', 'web_search', 'web_fetch', 'zuratax_search', 'zuratax_read'], true) || empty($call['id'])) {
                        throw new RuntimeException('Неизвестный инструмент.');
                    }
                    try {
                        $arguments = json_decode($call['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
                        if (! is_array($arguments)) {
                            throw new RuntimeException('Некорректные аргументы инструмента.');
                        }
                        $result = $call['function']['name'] === 'http_request' ? $http->execute($arguments, $message)
                            : (str_starts_with($call['function']['name'], 'zuratax_') ? app(ChatDataTool::class)->execute($call['function']['name'], $arguments, $message) : app(ChatWebTool::class)->execute($call['function']['name'], $arguments, $message));
                    } catch (ValidationException $e) {
                        $result = ['error' => 'Некорректные аргументы инструмента.', 'fields' => array_keys($e->errors())];
                    } catch (\JsonException $e) {
                        $result = ['error' => 'Аргументы инструмента должны быть JSON-объектом.'];
                    } catch (RuntimeException $e) {
                        $result = ['error' => $e->getMessage()];
                    }
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
                }
                $content .= $content !== '' ? "\n\n" : '';
            }
            $checkpoint('running');
            if (trim($content) === '') {
                throw new RuntimeException('Модель вернула пустой ответ.');
            }
            $usage['context_estimate'] = $context->estimate($messages);
            ChatMessage::whereKey($message->id)->whereIn('status', ChatMessage::ACTIVE)
                ->update(['content' => $content, 'status' => 'completed', 'usage' => json_encode($usage), 'heartbeat_at' => now()]);
            $topic->touch();
        } catch (Throwable $e) {
            ChatMessage::whereKey($message->id)->whereIn('status', ChatMessage::ACTIVE)->update([
                'status' => 'failed',
                'content' => ChatVisibleText::filter($content ?? '', true)['text'],
                'error' => $e instanceof ConnectionException ? 'Не удалось связаться с сервером модели или дождаться ответа. Повторите попытку.' : (get_class($e) === RuntimeException::class ? mb_substr($e->getMessage(), 0, 250) : 'Не удалось получить ответ модели. Повторите попытку.'),
            ]);
            Log::warning('Chat reply failed', ['message_id' => $message->id, 'exception_type' => get_class($e)]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        ChatMessage::whereKey($this->messageId)->whereIn('status', ChatMessage::ACTIVE)
            ->update(['status' => 'failed', 'error' => 'Генерация прервана. Можно повторить запрос.']);
    }
}
