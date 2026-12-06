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
            $searchCount = 0;
            $repairs = 0;
            $maxTools = max(1, min(12, (int) config('chat.max_tool_calls', 8)));
            $maxRepairs = max(0, min(2, (int) config('chat.max_protocol_repairs', 2)));
            $completed = false;
            $started = microtime(true);
            for ($round = 0; $round < $maxTools + $maxRepairs + 1; $round++) {
                $beforeRound = $content;
                $lastCheck = 0;
                $checkpoint('running');
                $definitions = $toolCount < $maxTools && microtime(true) - $started < 600 ? $tools->definitions($group) : [];
                if ($searchCount >= 3) {
                    $definitions = array_values(array_filter($definitions, fn (array $definition): bool => $definition['function']['name'] !== 'web_search'));
                }
                if (! $definitions) {
                    $messages[0]['content'] .= "\n\n".'Инструменты больше недоступны на этом шаге. Дай итоговый ответ по уже полученным данным: выводы, подтверждающие факты и ссылки. Если страниц не удалось прочитать, прямо скажи об этом. Не изображай новые вызовы инструментов.';
                }
                $roundContent = '';
                $messages = $context->fitToolResults($messages, (int) config('chat.context_tokens') - (int) config('chat.output_tokens') - 4096);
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
                    }, $definitions);
                if (ChatVisibleText::filter($roundContent, true)['invalid']) {
                    if (! empty($usage['tool_calls'])) {
                        // Structured calls remain authoritative; ignore their textual duplicate.
                        $roundContent = ChatVisibleText::filter($roundContent, true)['text'];
                        $content = $beforeRound.$roundContent;
                    } else {
                        $content = $beforeRound;
                        ChatMessage::whereKey($message->id)->whereIn('status', ChatMessage::ACTIVE)->update(['content' => $content]);
                        if (++$repairs > $maxRepairs) {
                            throw new RuntimeException('Модель не смогла оформить вызов инструмента после автоматического исправления. Уже полученные результаты сохранены.');
                        }
                        $messages[0]['content'] .= "\n\n".'Предыдущий вызов инструмента не соответствует доступной схеме или оборван. Он НЕ выполнен. Продолжи исходный запрос: используй только доступные инструменты, передай все обязательные параметры и полностью заверши вызов в нативном формате модели. Не помещай вызов в блок кода или цитату. Если tools отсутствуют, дай итог по уже прочитанным результатам.';

                        continue;
                    }
                }
                $calls = $usage['tool_calls'] ?? [];
                unset($usage['tool_calls']);
                if (! $calls) {
                    $completed = true;
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $roundContent ?: null, 'tool_calls' => $calls];
                foreach ($calls as $call) {
                    $toolCount++;
                    if ($toolCount > $maxTools) {
                        $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode(['error' => 'Лимит инструментов исчерпан. Сформулируй итог по полученным данным.'], JSON_UNESCAPED_UNICODE)];

                        continue;
                    }
                    $lastCheck = 0;
                    $checkpoint('running');
                    $tools->context($group->user, $group->scope, $group);
                    if (! in_array($call['function']['name'] ?? '', array_column(array_column($definitions, 'function'), 'name'), true) || empty($call['id'])) {
                        throw new RuntimeException('Неизвестный инструмент.');
                    }
                    if ($call['function']['name'] === 'web_search' && $searchCount >= 3) {
                        $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => 'Лимит поиска исчерпан. Прочитай уже найденные страницы через web_fetch.'];

                        continue;
                    }
                    if ($call['function']['name'] === 'web_search' && ++$searchCount === 3) {
                        $messages[0]['content'] .= "\nПоиск больше недоступен. Прочитай подходящие найденные страницы через web_fetch и сформулируй выводы. Не выдавай сниппеты за прочитанные страницы.";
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
            if (! $completed) {
                throw new RuntimeException('Не удалось получить итоговый ответ. Результаты инструментов сохранены.');
            }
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
