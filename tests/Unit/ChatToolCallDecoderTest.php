<?php

namespace Tests\Unit;

use App\Services\ChatToolCallDecoder;
use PHPUnit\Framework\TestCase;

class ChatToolCallDecoderTest extends TestCase
{
    private function tools(): array
    {
        return [['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['properties' => ['query' => ['type' => 'string'], 'page' => ['type' => 'integer']], 'required' => ['query']]]]];
    }

    public function test_native_kat_call_supports_prose_unicode_and_typed_parameters(): void
    {
        $calls = (new ChatToolCallDecoder)->decode("Поищу.\n<tool_call>\n<function=web_search>\n<parameter=query>PHP & документация</parameter>\n<parameter=page>2</parameter>\n</function>\n</tool_call>", $this->tools(), 'stop');
        $this->assertCount(1, $calls);
        $this->assertSame(['query' => 'PHP & документация', 'page' => 2], json_decode($calls[0]['function']['arguments'], true));
    }

    public function test_incomplete_quoted_disallowed_and_ambiguous_calls_are_rejected(): void
    {
        $good = '<tool_call><function=web_search><parameter=query>docs</parameter></function></tool_call>';
        foreach (['```xml'.$good.'```', '`'.$good.'`', $good.' this is an example', substr($good, 0, -12), str_replace('web_search', 'shell_exec', $good), str_replace('</function>', '<parameter=query>other</parameter></function>', $good), str_replace('query', 'secret', $good), str_replace('</function>', '<parameter=page>wrong</parameter></function>', $good)] as $text) {
            $this->assertSame([], (new ChatToolCallDecoder)->decode($text, $this->tools(), 'stop'));
        }
        $this->assertSame([], (new ChatToolCallDecoder)->decode($good, [], 'stop'));
        $this->assertSame([], (new ChatToolCallDecoder)->decode($good, $this->tools(), 'length'));
    }
}
