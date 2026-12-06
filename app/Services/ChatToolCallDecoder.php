<?php

namespace App\Services;

use JsonException;

class ChatToolCallDecoder
{
    /** Decode only a complete native KAT/Qwen3-Coder call emitted by the model.
     * Never pass user messages, history or tool results into this method.
     * Execution and authorization remain the responsibility of the existing tools.
     */
    public function decode(string $text, array $tools, ?string $finish): array
    {
        if (! $tools || ! in_array($finish, ['stop', 'tool_calls'], true) || strlen($text) > 24000
            || str_contains($text, '```') || str_contains($text, '~~~') || str_contains($text, '`')) {
            return [];
        }
        $start = strpos($text, '<tool_call>');
        if ($start === false || str_contains(substr($text, 0, $start), '<tool_call')) {
            return [];
        }
        $tail = trim(substr($text, $start));
        $definitions = array_column(array_column($tools, 'function'), null, 'name');
        $calls = [];
        while ($tail !== '') {
            if (count($calls) >= 3 || ! preg_match('~\A<tool_call>\s*<function=([a-zA-Z_][a-zA-Z0-9_]*)>\s*([\s\S]*?)\s*</function>\s*</tool_call>~', $tail, $match)) {
                return [];
            }
            $name = $match[1];
            if (! isset($definitions[$name])) {
                return [];
            }
            $schema = $definitions[$name]['parameters'] ?? [];
            $parameters = trim($match[2]);
            $arguments = [];
            while ($parameters !== '') {
                if (! preg_match('~\A<parameter=([a-zA-Z_][a-zA-Z0-9_]*)>([\s\S]*?)</parameter>~', $parameters, $parameter)) {
                    return [];
                }
                $key = $parameter[1];
                if (array_key_exists($key, $arguments) || ! isset($schema['properties'][$key])
                    || preg_match('~</?(?:tool_call|function|parameter)\b~', $parameter[2])) {
                    return [];
                }
                $value = trim($parameter[2]);
                $property = $schema['properties'][$key];
                $type = $property['type'] ?? 'string';
                if ($type !== 'string') {
                    try {
                        $value = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        return [];
                    }
                    $valid = match ($type) {
                        'integer' => is_int($value), 'number' => is_int($value) || is_float($value),
                        'boolean' => is_bool($value), 'array' => is_array($value) && array_is_list($value),
                        'object' => is_array($value), default => false,
                    };
                    if (! $valid) {
                        return [];
                    }
                }
                if (isset($property['enum']) && ! in_array($value, $property['enum'], true)) {
                    return [];
                }
                $arguments[$key] = $value;
                $parameters = trim(substr($parameters, strlen($parameter[0])));
            }
            foreach ($schema['required'] ?? [] as $required) {
                if (! array_key_exists($required, $arguments)) {
                    return [];
                }
            }
            $calls[] = ['id' => 'kat_'.bin2hex(random_bytes(12)), 'type' => 'function',
                'function' => ['name' => $name, 'arguments' => json_encode((object) $arguments, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]];
            $tail = trim(substr($tail, strlen($match[0])));
        }

        return $calls;
    }
}
