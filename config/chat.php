<?php

return [
    'base_url' => env('CHAT_MODEL_BASE_URL', 'https://188.242.224.174/v1'),
    'api_key' => env('CHAT_MODEL_API_KEY'),
    'model' => env('CHAT_MODEL', 'kat-coder-v2.5-dev-q4-k-s-b60'),
    'context_tokens' => (int) env('CHAT_CONTEXT_TOKENS', 65536),
    'max_tool_calls' => 8,
    'max_protocol_repairs' => 2,
    'output_tokens' => (int) env('CHAT_OUTPUT_TOKENS', 4096),
    'search_base_url' => env('CHAT_SEARCH_BASE_URL'),
    'search_api_key' => env('CHAT_SEARCH_API_KEY'),
];
