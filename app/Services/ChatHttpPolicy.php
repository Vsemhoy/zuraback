<?php

namespace App\Services;

use RuntimeException;

class ChatHttpPolicy
{
    public function parse(string $url): array
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new RuntimeException('Некорректный HTTP-адрес.');
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $scheme = strtolower($parts['scheme'] ?? '');
        if (! $parts || ! in_array($scheme, ['http', 'https'], true) || ! preg_match('/^[a-z0-9.-]+$/', $host)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || str_ends_with($host, '.')) {
            throw new RuntimeException('Нужен HTTP(S)-адрес без логина и фрагмента.');
        }
        $path = $parts['path'] ?? '/';
        // Reject ambiguous normalization, encoded separators, nested escapes and traversal.
        if (preg_match('/%(?![0-9a-f]{2})|%(?:2f|5c|25|00|0a|0d)/i', $url)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)|\\\\|[\x00-\x20\x7f]~', rawurldecode($path))) {
            throw new RuntimeException('Неоднозначный путь запрещён.');
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Некорректный порт.');
        }
        $protected = array_filter(['zuratax.com', 'zuraback', '31.192.111.158',
            parse_url(config('app.url'), PHP_URL_HOST), parse_url(config('chat.base_url'), PHP_URL_HOST), parse_url((string) config('chat.search_base_url'), PHP_URL_HOST)]);
        foreach ($protected as $domain) {
            if ($host === strtolower($domain) || str_ends_with($host, '.'.strtolower($domain))) {
                throw new RuntimeException('Адрес Zuratax или сервиса модели недоступен через HTTP-инструмент.');
            }
        }

        return ['host' => $host, 'port' => $port, 'origin' => "$scheme://$host:$port", 'path' => $path];
    }

    public function authorize(string $url, string $method, array $rules): array
    {
        if (! in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            throw new RuntimeException('Метод не разрешён.');
        }
        $target = $this->parse($url);
        foreach ($rules as $rule) {
            $allowed = $this->parse($rule['url']);
            $prefix = rtrim($allowed['path'], '/');
            if ($allowed['origin'] === $target['origin'] && in_array($method, $rule['methods'], true)
                && ($prefix === '' || $target['path'] === $prefix || str_starts_with($target['path'], $prefix.'/'))) {
                return $target;
            }
        }
        throw new RuntimeException('Адрес или метод не разрешён настройками группы.');
    }

    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $records = dns_get_record($host, DNS_A);

        return array_values(array_unique(array_filter(array_map(fn ($record) => $record['ip'] ?? $record['ipv6'] ?? null, $records ?: []))));
    }

    public function publicAddresses(string $host): array
    {
        $addresses = $this->resolve($host);
        if (! $addresses) {
            throw new RuntimeException('DNS не вернул адрес сервера.');
        }
        $protected = ['31.192.111.158'];
        foreach (array_filter(['zuratax.com', parse_url(config('app.url'), PHP_URL_HOST), parse_url(config('chat.base_url'), PHP_URL_HOST), parse_url((string) config('chat.search_base_url'), PHP_URL_HOST)]) as $ownHost) {
            $protected = [...$protected, ...$this->resolve($ownHost)];
        }
        foreach ($addresses as $ip) {
            // Public IPv4 only for now: avoids mapped/transition IPv6 and ambiguous numeric hosts.
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                || in_array($ip, $protected, true) || preg_match('/^(0\.|127\.|169\.254\.|192\.0\.|192\.88\.99\.|198\.(18|19)\.|22[4-9]\.|2[3-5]\d\.)/', $ip)
                || (ip2long($ip) >= ip2long('100.64.0.0') && ip2long($ip) <= ip2long('100.127.255.255'))) {
                throw new RuntimeException('Внутренние, служебные адреса и адреса Zuratax запрещены.');
            }
        }

        return $addresses;
    }
}
