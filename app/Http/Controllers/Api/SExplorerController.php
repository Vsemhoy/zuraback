<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListSExplorerTopicsRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

class SExplorerController extends Controller
{
    private function fetch(string $path, array $query = [], bool $post = false): array
    {
        abort_if(request()->user()->type === 'agent' || request()->session()->get('contractor.actor_id'), 403);
        $base = rtrim((string) config('sexplorer.base_url'), '/');
        abort_unless(config('sexplorer.api_key') && str_starts_with($base, 'https://'), 503, 'SExplorer ещё не настроен.');
        $client = Http::withToken(config('sexplorer.api_key'))->acceptJson()->connectTimeout(5)->timeout(20)->withoutRedirecting();
        if (config('sexplorer.proxy')) {
            $client = $client->withOptions(['proxy' => config('sexplorer.proxy')]);
        }
        try {
            $response = $post ? $client->post($base.$path, []) : $client->get($base.$path, $query);
        } catch (ConnectionException) {
            abort(503, 'Не удалось связаться с SExplorer. Повторите позже.');
        }
        abort_if($response->status() === 404, 404, 'Запись или файл больше не доступны.');
        abort_if(in_array($response->status(), [409, 410], true), 409, 'Файл ещё не готов или уже удалён из буфера.');
        abort_unless($response->successful() && is_array($response->json()), 503, 'SExplorer временно недоступен.');

        return $response->json();
    }

    public function topics(ListSExplorerTopicsRequest $request): JsonResponse
    {
        $data = $this->fetch('/v1/topics', [...$request->validated(), 'limit' => 50]);
        abort_unless(isset($data['items']) && is_array($data['items']), 502);
        $items = array_map(fn (array $row): array => Arr::only($row, ['id', 'source', 'section', 'category', 'title', 'url', 'published_at', 'status', 'torrent_available']), $data['items']);

        return response()->json(['items' => $items, 'next_cursor' => $data['next_cursor'] ?? null])->header('Cache-Control', 'no-store');
    }

    public function status(): JsonResponse
    {
        $data = $this->fetch('/v1/status');
        $sources = array_map(function (array $source): array {
            $sections = collect($source['sections'] ?? [])->keyBy('section');

            return [
                ...Arr::only($source, ['id', 'enabled', 'initial_cutoff', 'initial_coverage_complete', 'limits']),
                'state' => Arr::only($source['state'] ?? [], ['status', 'started_at', 'finished_at']),
                'has_error' => ! empty($source['state']['error']),
                'sections' => array_map(function (array $section) use ($sections): array {
                    $progress = $sections->get($section['section'], []);

                    return [...Arr::only($section, ['section', 'name', 'root']),
                        'visited' => ! empty($section['last_visit']),
                        'last_complete' => $progress['last_complete'] ?? null,
                        'has_error' => ! empty($progress['last_error'])];
                }, $source['discovered_sections'] ?? []),
            ];
        }, $data['sources'] ?? []);

        return response()->json(['sources' => $sources, 'counts' => array_map(fn (array $row): array => Arr::only($row, ['source', 'status', 'count']), $data['counts'] ?? []),
            'latest_scan' => Arr::only($data['latest_scan'] ?? [], ['started_at', 'finished_at', 'status'])])->header('Cache-Control', 'no-store');
    }

    public function link(string $topic): JsonResponse
    {
        $data = $this->fetch('/v1/topics/'.$topic.'/download-link', post: true);
        $base = rtrim((string) config('sexplorer.base_url'), '/');
        abort_unless(is_string($data['url'] ?? null) && preg_match('~^'.preg_quote($base, '~').'/d/[A-Za-z0-9_-]+$~D', $data['url']), 502, 'SExplorer вернул некорректную ссылку.');

        return response()->json(Arr::only($data, ['url', 'expires_at', 'size']))->header('Cache-Control', 'no-store');
    }
}
