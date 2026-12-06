<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ChatModelClient
{
    public function stream(array $messages, string $model, int $maxTokens, Closure $onDelta, array $tools = []): array
    {
        if (! config('chat.api_key')) {
            throw new RuntimeException('Модель не настроена.');
        }
        $url = rtrim((string) config('chat.base_url'), '/').'/chat/completions';
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Требуется HTTPS модели.');
        }
        $response = Http::withToken(config('chat.api_key'))->acceptJson()->connectTimeout(10)->timeout(180)
            ->withOptions(['stream' => true, 'read_timeout' => 45, 'allow_redirects' => false])
            ->post($url, ['model' => $model, 'messages' => $messages, 'stream' => true,
                'stream_options' => ['include_usage' => true], 'max_tokens' => $maxTokens, 'temperature' => 0.3,
                ...($tools ? ['tools' => $tools, 'tool_choice' => 'auto', 'parallel_tool_calls' => false] : [])]);
        if (! $response->successful()) {
            throw new RuntimeException('Сервис модели вернул HTTP '.$response->status());
        }
        $stream = $response->toPsrResponse()->getBody();
        $buffer = '';
        $usage = [];
        $calls = [];
        $modelText = '';
        $finished = false;
        $started = microtime(true);
        try {
            while (! $stream->eof()) {
                if (microtime(true) - $started > 180) {
                    throw new RuntimeException('Истекло время ответа модели.');
                }
                $buffer .= $stream->read(1024);
                if (strlen($buffer) > 262144) {
                    throw new RuntimeException('Некорректный поток модели.');
                }
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $end), "\r");
                    $buffer = substr($buffer, $end + 1);
                    if (! str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $data = trim(substr($line, 5));
                    if ($data === '[DONE]') {
                        $finished = true;
                        break 2;
                    }
                    if ($data === '') {
                        continue;
                    }
                    $event = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
                    if (isset($event['error'])) {
                        throw new RuntimeException('Ошибка потока модели.');
                    }
                    if (! empty($event['choices'][0]['delta']['tool_calls']) && ! $tools) {
                        throw new RuntimeException('Модель запросила недоступный инструмент.');
                    }
                    foreach ($event['choices'][0]['delta']['tool_calls'] ?? [] as $part) {
                        $index = $part['index'] ?? -1;
                        if (! is_int($index) || $index < 0 || $index > 2) {
                            throw new RuntimeException('Слишком много вызовов инструментов.');
                        }
                        $calls[$index] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                        $calls[$index]['id'] .= $part['id'] ?? '';
                        $calls[$index]['function']['name'] .= $part['function']['name'] ?? '';
                        $calls[$index]['function']['arguments'] .= $part['function']['arguments'] ?? '';
                        if (strlen(json_encode($calls)) > 24000) {
                            throw new RuntimeException('Слишком большой вызов инструмента.');
                        }
                    }
                    $delta = $event['choices'][0]['delta']['content'] ?? '';
                    if (is_string($delta) && $delta !== '') {
                        $modelText .= $delta;
                        if (strlen($modelText) > 100000) {
                            throw new RuntimeException('Превышен размер ответа модели.');
                        }
                        $onDelta($delta);
                    }
                    if (isset($event['usage'])) {
                        $usage = [...$usage, ...$event['usage']];
                    }
                    if (isset($event['choices'][0]['finish_reason'])) {
                        $usage['finish_reason'] = $event['choices'][0]['finish_reason'];
                    }
                }
            }
        } finally {
            $stream->close();
        }
        if (! $finished) {
            throw new RuntimeException('Поток модели оборвался.');
        }

        if (! $calls) {
            $calls = app(ChatToolCallDecoder::class)->decode($modelText, $tools, $usage['finish_reason'] ?? null);
            if ($calls) {
                $usage['finish_reason'] = 'tool_calls';
                $usage['tool_call_format'] = 'kat_xml';
            }
        }

        if ($calls) {
            if (($usage['finish_reason'] ?? '') !== 'tool_calls') {
                throw new RuntimeException('Незавершённый вызов инструмента.');
            }
            $usage['tool_calls'] = array_values($calls);
        }

        return $usage;
    }
}
