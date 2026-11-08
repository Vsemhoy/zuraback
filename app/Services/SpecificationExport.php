<?php

namespace App\Services;

use App\Models\Scope;
use App\Models\Specification;
use App\Models\SpecificationRevision;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SpecificationExport
{
    public function __construct(
        private readonly SpecificationService $specifications,
        private readonly SpecificationDocx $word,
        private readonly OfficePdfConverter $office,
    ) {}

    public function download(Request $request, Scope $scope, Specification $document, string $format, ?SpecificationRevision $version = null): StreamedResponse
    {
        [$source, $filename] = $this->source($request, $scope, $document, $version);
        $pdf = $format === 'pdf';
        abort_if($pdf && ! $this->office->available(), 503, 'Экспорт в PDF недоступен: LibreOffice не настроен. Скачайте Word.');
        $workspace = storage_path('app/private/specification-exports/'.Str::ulid());
        File::ensureDirectoryExists($workspace, 0700);
        try {
            $path = $workspace.'/source.docx';
            $this->word->write($path, $this->rows($source));
            if ($pdf) {
                try {
                    $path = $this->office->convert($workspace, 'docx');
                } catch (RuntimeException $exception) {
                    report($exception);
                    abort(503, 'Не удалось сформировать PDF. Попробуйте ещё раз или скачайте Word.');
                }
            }
            $bytes = File::get($path);
        } finally {
            File::deleteDirectory($workspace);
        }

        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, $filename.'.'.$format, [
            'Content-Type' => $pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function source(Request $request, Scope $scope, Specification $document, ?SpecificationRevision $version): array
    {
        return DB::transaction(function () use ($request, $scope, $document, $version): array {
            $document = Specification::query()->where('scope_id', $scope->id)->lockForUpdate()->findOrFail($document->id);
            $this->specifications->authorize($request, $scope, $document);
            abort_if($version && $version->specification_id !== $document->id, 404);
            if (! $version && $document->status === 'approved') {
                $version = $document->revisions()->orderByDesc('version')->firstOrFail();
            }
            $code = 'SPC-'.$document->number;
            if ($version) {
                return [[...$version->snapshot, 'label' => "$code · Утверждённая версия ".$version->version], "$code-v".$version->version];
            }

            return [[
                'document' => $document->only(['title', 'description']),
                'label' => "$code · Черновик · Редакция ".$document->revision,
                'composition' => $document->composition ?? [],
                'items' => $document->items()->get(['id', 'parent_id', 'sort_order', 'title', 'content', 'blocks', 'acceptance_criteria'])->toArray(),
            ], "$code-draft-r".$document->revision];
        });
    }

    private function rows(array $source): iterable
    {
        $items = array_column($source['items'] ?? [], null, 'id');
        $composition = $source['composition'] ?? [];
        $rank = [];
        foreach ($composition as $block) {
            if ($block['type'] === 'master') {
                foreach ($block['item_ids'] as $id) {
                    $rank[$id] ??= count($rank);
                }
            }
        }
        $children = [];
        foreach ($items as $id => $item) {
            $parent = $item['parent_id'] ?? '';
            $children[isset($items[$parent]) ? $parent : ''][$id] = $item;
        }
        foreach ($children as &$siblings) {
            uasort($siblings, fn (array $a, array $b): int => [$rank[$a['id']] ?? PHP_INT_MAX, $a['sort_order'] ?? 0, $a['id']]
                <=> [$rank[$b['id']] ?? PHP_INT_MAX, $b['sort_order'] ?? 0, $b['id']]);
        }
        unset($siblings);
        yield ['type' => 'title', 'text' => $source['document']['title']];
        yield ['type' => 'meta', 'text' => $source['label']];
        yield ['type' => 'markdown', 'text' => $source['document']['description'] ?? ''];
        $seen = [];
        $number = 0;
        yield from $this->level($composition, $children, '', '', 0, [], $seen, $number);
        foreach ($items as $id => $item) {
            if (! isset($seen[$id])) {
                yield from $this->point($item, $children, (string) ++$number, 1, $seen);
            }
        }
    }

    private function level(array $blocks, array &$children, string $parent, string $prefix, int $depth, array $criteria, array &$seen, int &$number): iterable
    {
        $direct = $children[$parent] ?? [];
        foreach ($blocks as $block) {
            if ($block['type'] !== ($parent === '' ? 'master' : 'subpoints')) {
                yield $block;

                continue;
            }
            if (! empty($block['title'])) {
                yield ['type' => 'label', 'text' => $block['title']];
            }
            foreach ($block['item_ids'] as $id) {
                if (isset($direct[$id]) && ! isset($seen[$id])) {
                    yield from $this->point($direct[$id], $children, $prefix.(++$number), $depth + 1, $seen);
                }
            }
        }
        if ($criteria !== []) {
            yield ['type' => 'label', 'text' => 'Критерии приёмки'];
            foreach ($criteria as $criterion) {
                yield ['type' => 'bullet', 'text' => $criterion];
            }
        }
        foreach ($direct as $id => $item) {
            if (! isset($seen[$id])) {
                yield from $this->point($item, $children, $prefix.(++$number), $depth + 1, $seen);
            }
        }
    }

    private function point(array $item, array &$children, string $outline, int $depth, array &$seen): iterable
    {
        $seen[$item['id']] = true;
        yield ['type' => 'heading', 'text' => $outline.' '.$item['title'], 'depth' => $depth];
        yield ['type' => 'markdown', 'text' => $item['content'] ?? ''];
        $number = 0;
        yield from $this->level($item['blocks'] ?? [], $children, $item['id'], $outline.'.', $depth, $item['acceptance_criteria'] ?? [], $seen, $number);
    }
}
