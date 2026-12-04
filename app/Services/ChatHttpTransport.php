<?php

namespace App\Services;

class ChatHttpTransport
{
    public function request(string $url, string $method, array $target, array $addresses, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        $buffer = '';
        $responseHeaders = [];
        $headerBytes = 0;
        $truncated = false;
        $started = microtime(true);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.implode(',', $addresses)],
            CURLOPT_HTTPHEADER => array_map(fn ($name, $value) => "$name: $value", array_keys($headers), $headers),
            CURLOPT_USERAGENT => 'Zuratax-Chat/1.0', CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$buffer, &$truncated): int {
                if (strlen($buffer) + strlen($chunk) > 262144) {
                    $truncated = true;

                    return 0;
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$responseHeaders, &$headerBytes): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 32768) {
                    return 0;
                }
                $parts = explode(':', $line, 2);
                $name = strtolower(trim($parts[0]));
                if (count($parts) === 2 && in_array($name, ['content-type', 'content-length', 'location', 'etag', 'last-modified', 'retry-after'], true)) {
                    $responseHeaders[$name] = mb_substr(trim($parts[1]), 0, 2048);
                }

                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body ?? '');
        }
        try {
            $success = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $type = strtolower((string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
            $error = $success === false && ! $truncated;
        } finally {
            curl_close($curl);
        }
        $text = str_starts_with($type, 'text/') || preg_match('~(?:json|xml|javascript|x-www-form-urlencoded)~', $type);
        if (str_contains($type, 'html')) {
            $buffer = preg_replace('~<(script|style|nav|noscript)\b[^>]*>[\s\S]*?</\1>~i', '', $buffer);
            $buffer = preg_replace('~</?(p|div|h[1-6]|li|br|tr|section|article)\b[^>]*>~i', "\n", $buffer);
            $buffer = html_entity_decode(strip_tags($buffer), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $buffer = preg_replace('/\n[\s\n]*\n/', "\n\n", $buffer);
        }
        $buffer = mb_convert_encoding($buffer, 'UTF-8', 'UTF-8');

        return [
            'status_code' => $status, 'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            'headers' => $responseHeaders, 'body' => $text ? mb_strcut($buffer, 0, 6000, 'UTF-8') : '',
            'binary' => ! $text && $buffer !== '', 'truncated' => $truncated || ($text && strlen($buffer) > 6000),
            'redirect_followed' => false,
            'error' => $error ? 'Запрос не завершён: сеть, TLS или лимит ожидания.' : null,
            'outcome_unknown' => $error && $method === 'POST',
        ];
    }
}
