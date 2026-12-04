<?php

namespace App\Services;

class ChatVisibleText
{
    /** Hide malformed protocol output outside fenced examples; never execute it. */
    public static function filter(string $text, bool $complete = false): array
    {
        $invalid = false;
        $clean = preg_replace_callback('/(```[\s\S]*?(?:```|\z)|~~~[\s\S]*?(?:~~~|\z))|(<tool_call\b[\s\S]*?(?:<\/tool_call\s*>|\z))/i', function (array $match) use (&$invalid): string {
            if (($match[1] ?? '') !== '') {
                return $match[1];
            }
            $invalid = true;

            return '';
        }, $text);
        if (! $complete) {
            $marker = '<tool_call';
            for ($length = strlen($marker); $length > 0; $length--) {
                if (str_ends_with(strtolower($clean), substr($marker, 0, $length))) {
                    $clean = substr($clean, 0, -$length);
                    break;
                }
            }
        }

        return ['text' => $clean, 'invalid' => $invalid];
    }
}
