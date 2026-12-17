<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookBlockGroup;
use App\Models\BookPage;
use App\Models\Contact;
use App\Models\Fact;
use App\Models\LoreEntry;
use App\Models\Scope;
use App\Services\ContractorAccessService;
use App\Services\ContractorContext;
use App\Services\PrivateRecordAccessService;
use App\Services\ScopeModuleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    private const TYPES = ['fact', 'contact', 'task', 'project', 'book', 'book_page', 'book_block', 'lore', 'event'];

    public function __construct(
        private readonly ContractorAccessService $access,
        private readonly ContractorContext $context,
        private readonly PrivateRecordAccessService $privateRecords,
    ) {}

    public function index(Request $request, Scope $scope): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:200'],
            'types' => ['nullable', 'string', 'max:100'],
            'project_id' => ['nullable', 'string', 'max:26'],
            'user_id' => ['nullable', 'string', 'max:26'],
            'completed_by' => ['nullable', 'ulid'],
            'created_by' => ['nullable', 'ulid'],
            'status' => ['nullable', 'string', 'max:40'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $needle = trim($data['q']);
        $pattern = '%'.$needle.'%';
        $types = array_values(array_filter($this->types($data['types'] ?? null), fn (string $type): bool => ($module = ScopeModuleService::entityModule($type)) === null || $scope->moduleEnabled($module)));
        $filters = [
            'project_id' => $data['project_id'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'status' => $data['status'] ?? null,
            'date_from' => $data['date_from'] ?? null,
            'date_to' => $data['date_to'] ?? null,
        ];
        if (! empty($data['completed_by']) || ! empty($data['created_by'])) {
            $types = array_values(array_intersect($types, ['task']));
        }
        $actor = $this->context->actor($request);
        $results = collect();

        if ($this->wants($types, 'task') && $this->access->allows($actor, $scope, 'task.view')) {
            $query = $this->access->constrainTasks($scope->tasks()->getQuery(), $actor, $scope)
                ->with(['project:id,title,key,color', 'assignee:id,name']);
            $query->when($data['completed_by'] ?? null, fn (Builder $items, string $id): Builder => $items->where('assignee_id', $id)->where('status', 'done'));
            $query->when($data['created_by'] ?? null, fn (Builder $items, string $id): Builder => $items->where('created_by', $id));
            $this->text($query, ['task_key', 'title', 'description', 'result'], $pattern);
            $this->dates($query, $filters);
            $query->when($filters['project_id'], fn (Builder $items, string $id): Builder => $items->where('project_id', $id));
            $query->when($filters['status'], fn (Builder $items, string $status): Builder => $items->where('status', $status));
            $query->when($filters['user_id'], fn (Builder $items, string $id): Builder => $items->where(fn (Builder $users): Builder => $users
                ->where('created_by', $id)->orWhere('assignee_id', $id)->orWhere('customer_id', $id)->orWhere('delegated_agent_id', $id)));
            $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(fn ($task): array => $this->result(
                'task',
                $task->id,
                $task->title,
                $task->task_key.($task->project ? ' · '.$task->project->title : ''),
                $this->excerpt($task->description ?: $task->result, $needle),
                "/tasks/{$task->id}/edit",
                $task->updated_at,
                $needle,
                $task->task_key,
                ['status' => $task->status, 'project' => $task->project, 'user' => $task->assignee],
            )));
        }

        if ($this->wants($types, 'project') && $this->access->allows($actor, $scope, 'task.view')) {
            $query = $this->access->constrainProjects($scope->projects()->getQuery(), $actor, $scope);
            $this->text($query, ['key', 'title', 'description', 'result'], $pattern);
            $this->dates($query, $filters);
            $query->when($filters['project_id'], fn (Builder $items, string $id): Builder => $items->whereKey($id));
            $query->when($filters['status'], fn (Builder $items, string $status): Builder => $items->where('status', $status));
            $query->when($filters['user_id'], fn (Builder $items, string $id): Builder => $items->where(fn (Builder $users): Builder => $users
                ->where('created_by', $id)
                ->orWhereHas('members', fn (Builder $members): Builder => $members->where('user_id', $id)->where('is_active', true))));
            $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(fn ($project): array => $this->result(
                'project',
                $project->id,
                $project->title,
                $project->key,
                $this->excerpt($project->description ?: $project->result, $needle),
                "/projects?project={$project->id}",
                $project->updated_at,
                $needle,
                $project->key,
                ['status' => $project->status, 'color' => $project->color],
            )));
        }

        if (array_intersect($types, ['book', 'book_page', 'book_block'])
            && ! $filters['status']
            && $this->access->allows($actor, $scope, 'book.view')) {
            $bookQuery = $this->access->constrainBooks($scope->books()->getQuery(), $actor, $scope);
            $bookQuery->when($filters['project_id'], fn (Builder $items, string $id): Builder => $items->where('project_id', $id));
            $bookIds = (clone $bookQuery)->select('books.id');

            if ($this->wants($types, 'book')) {
                $query = clone $bookQuery;
                $query->with('project:id,title,key,color');
                $query->when($filters['user_id'], fn (Builder $items, string $id): Builder => $items->where('created_by', $id));
                $this->text($query, ['title', 'description', 'cover_svg_text'], $pattern);
                $this->dates($query, $filters);
                $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(fn ($book): array => $this->result(
                    'book',
                    $book->id,
                    $book->title,
                    $book->project ? $book->project->key.' · '.$book->project->title : 'Booker',
                    $this->excerpt($book->description, $needle),
                    "/books/{$book->id}",
                    $book->updated_at,
                    $needle,
                    null,
                    ['project' => $book->project],
                )));
            }

            if ($this->wants($types, 'book_page')) {
                $query = BookPage::query()->whereIn('book_id', $bookIds)->with('book:id,title');
                $this->text($query, ['title'], $pattern);
                $this->dates($query, $filters);
                $query->when($filters['user_id'], fn (Builder $items, string $id): Builder => $items->where('created_by', $id));
                $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(fn ($page): array => $this->result(
                    'book_page',
                    $page->id,
                    $page->title,
                    $page->book->title,
                    null,
                    "/books/{$page->book_id}/pages/{$page->id}",
                    $page->updated_at,
                    $needle,
                    null,
                    ['book_id' => $page->book_id],
                )));
            }

            if ($this->wants($types, 'book_block')) {
                $query = BookBlockGroup::query()
                    ->whereHas('page', fn (Builder $pages): Builder => $pages->whereIn('book_id', $bookIds))
                    ->whereHas('masterBlock', function (Builder $blocks) use ($pattern): void {
                        $this->text($blocks, ['title', 'content', 'search_text'], $pattern);
                    })
                    ->with(['page.book:id,title', 'masterBlock:id,group_id,title,content,search_text,updated_at']);
                $this->dates($query, $filters);
                $query->when($filters['user_id'], fn (Builder $items, string $id): Builder => $items->where('created_by', $id));
                $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(function ($group) use ($needle): array {
                    $block = $group->masterBlock;
                    $title = $block?->title ?: 'Блок '.($group->type ?? 'Booker');

                    return $this->result(
                        'book_block',
                        $group->id,
                        $title,
                        $group->page->book->title.' · '.$group->page->title,
                        $this->excerpt($block?->content ?: $block?->search_text, $needle),
                        "/books/{$group->page->book_id}/pages/{$group->page_id}/blocks/{$group->id}",
                        $block?->updated_at ?: $group->updated_at,
                        $needle,
                        null,
                        ['book_id' => $group->page->book_id, 'page_id' => $group->page_id, 'block_type' => $group->type],
                    );
                }));
            }
        }

        if ($this->wants($types, 'lore') && $this->access->allows($actor, $scope, 'task.view')) {
            $projectIds = $this->access->constrainProjects($scope->projects()->getQuery(), $actor, $scope)->pluck('id');
            $query = LoreEntry::query()->where('scope_id', $scope->id)
                ->where(fn (Builder $items) => $items->whereIn('project_id', $projectIds)
                    ->when($this->access->canAccessUnprojected($actor, $scope), fn (Builder $items) => $items->orWhereNull('project_id')))
                ->where(fn (Builder $items) => $items->where('visibility', '!=', 'private')->orWhere('created_by', $actor->id))
                ->with('project:id,title,key,color');
            $revisionMatch = function (Builder $revisions) use ($pattern, $filters): void {
                $this->text($revisions, ['title', 'content'], $pattern);
                $revisions->when($filters['status'], fn (Builder $items, string $status) => $items->where('status', $status));
            };
            $query->where(function (Builder $items) use ($pattern, $revisionMatch, $filters): void {
                $items->whereHas('revisions', $revisionMatch);
                if (! $filters['status']) {
                    $items->orWhere(function (Builder $codes) use ($pattern): void {
                        $this->text($codes, ['code'], $pattern);
                    });
                }
            })->with(['revisions' => fn ($revisions) => $revisions->orderByDesc('version')]);
            $query->when($filters['project_id'], fn (Builder $items, string $id) => $items->where('project_id', $id));
            $query->when($filters['user_id'], fn (Builder $items, string $id) => $items->where('created_by', $id));
            $this->dates($query, $filters);
            $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(function ($entry) use ($needle, $scope, $filters): array {
                $revision = $entry->revisions->first(fn ($revision) => (! $filters['status'] || $revision->status === $filters['status']) &&
                    (mb_stripos($revision->title, $needle) !== false || mb_stripos($revision->content, $needle) !== false)) ?? $entry->revisions->first();

                return $this->result('lore', $entry->id, $revision?->title ?? $entry->code,
                    $entry->code.($revision ? ' · Версия '.$revision->version : ''),
                    $this->excerpt($revision?->content, $needle), "/lore/{$scope->id}/{$entry->id}",
                    $entry->updated_at, $needle, $entry->code, ['status' => $revision?->status, 'project' => $entry->project]);
            }));
        }

        if ($this->wants($types, 'event') && $this->access->allows($actor, $scope, 'task.view')) {
            $projectIds = $this->access->constrainProjects($scope->projects()->getQuery(), $actor, $scope)->where('show_in_eventor', true)->pluck('id');
            $query = $scope->events()->getQuery()
                ->where(fn (Builder $items) => $items->whereIn('project_id', $projectIds)
                    ->when($this->access->canAccessUnprojected($actor, $scope), fn (Builder $items) => $items->orWhereNull('project_id')))
                ->when($scope->owner_id !== $actor->id, fn (Builder $items) => $items->where(fn (Builder $visible) => $visible->where('visibility', '!=', 'private')->orWhere('created_by', $actor->id)))
                ->with('project:id,title,key,color');
            $this->text($query, ['title', 'content', 'location'], $pattern);
            $this->dates($query, $filters);
            $query->when($filters['project_id'], fn (Builder $items, string $id) => $items->where('project_id', $id));
            $query->when($filters['status'], fn (Builder $items, string $status) => $items->where('status', $status));
            $query->when($filters['user_id'], fn (Builder $items, string $id) => $items->where(fn (Builder $users) => $users->where('created_by', $id)->orWhere('requester_id', $id)));
            $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(fn ($event): array => $this->result(
                'event', $event->id, $event->title, $event->location,
                $this->excerpt($event->content, $needle), "/events?scope={$scope->id}&event={$event->id}",
                $event->updated_at, $needle, null, ['status' => $event->status, 'project' => $event->project],
            )));
        }

        foreach (['fact' => Fact::class, 'contact' => Contact::class] as $type => $class) {
            if (! $this->wants($types, $type) || $filters['status']) {
                continue;
            }
            $query = $this->privateRecords->query($class, $actor, $scope);
            $query->when($filters['project_id'], fn (Builder $q, string $id) => $q->where('project_id', $id));
            $query->when($filters['user_id'], fn (Builder $q, string $id) => $q->where('created_by', $id));
            $this->dates($query, $filters);
            $query->where(function (Builder $q) use ($type, $pattern): void {
                $q->where($type === 'fact' ? 'label' : 'name', 'like', $pattern);
                if ($type === 'fact') {
                    $q->orWhere('context', 'like', $pattern)->orWhere('search_keywords', 'like', $pattern)
                        ->orWhere(fn (Builder $q) => $q->where('is_sensitive', false)->where('value', 'like', $pattern));
                } else {
                    $q->orWhere('company', 'like', $pattern)->orWhere('nickname', 'like', $pattern)->orWhere('role', 'like', $pattern)->orWhere('note_md', 'like', $pattern);
                }
            });
            $results = $results->concat($query->latest('updated_at')->limit(50)->get()->map(fn ($record): array => $this->result(
                $type, $record->id, $record->label ?? $record->name, $type === 'fact' ? 'Factor' : 'Contactor',
                $type === 'fact' ? ($record->is_sensitive ? null : $this->excerpt($record->value, $needle)) : $this->excerpt($record->note_md, $needle),
                '/'.($type === 'fact' ? 'factor' : 'contacts').'/'.$scope->id.'/'.$record->id, $record->updated_at, $needle
            )));
        }

        $sorted = $results->sort(function (array $left, array $right): int {
            return ($right['_score'] <=> $left['_score'])
                ?: strcmp((string) $right['updated_at'], (string) $left['updated_at']);
        })->values();
        $facets = $sorted->countBy('type')->map(fn (int $count, string $type): array => ['type' => $type, 'count' => $count])->values();
        $limit = (int) ($data['limit'] ?? 100);

        return response()->json(['data' => [
            'query' => $needle,
            'total' => $sorted->count(),
            'facets' => $facets,
            'results' => $sorted->take($limit)->map(fn (array $item): array => collect($item)->except('_score')->all())->values(),
        ]]);
    }

    /** @return array<int, string> */
    private function types(?string $types): array
    {
        return $types
            ? array_values(array_intersect(self::TYPES, array_filter(explode(',', $types))))
            : self::TYPES;
    }

    /** @param array<int, string> $types */
    private function wants(array $types, string $type): bool
    {
        return in_array($type, $types, true);
    }

    /** @param array<int, string> $columns */
    private function text(Builder $query, array $columns, string $pattern): void
    {
        $patterns = array_values(array_unique([
            $pattern,
            mb_convert_case($pattern, MB_CASE_TITLE, 'UTF-8'),
            mb_strtoupper($pattern, 'UTF-8'),
        ]));
        $query->where(function (Builder $match) use ($columns, $patterns): void {
            foreach ($columns as $column) {
                foreach ($patterns as $variant) {
                    $match->orWhere($column, 'like', $variant);
                }
            }
        });
    }

    /** @param array<string, mixed> $filters */
    private function dates(Builder $query, array $filters): void
    {
        $query->when($filters['date_from'], fn (Builder $items, string $date): Builder => $items->whereDate('created_at', '>=', $date));
        $query->when($filters['date_to'], fn (Builder $items, string $date): Builder => $items->whereDate('created_at', '<=', $date));
    }

    /** @param array<string, mixed> $meta */
    private function result(string $type, string $id, string $title, ?string $subtitle, ?string $snippet, string $href, $updatedAt, string $needle, ?string $key = null, array $meta = []): array
    {
        $search = mb_strtolower($needle);
        $name = mb_strtolower($title);
        $literal = mb_strtolower((string) $key);
        $score = $literal === $search ? 100
            : ($name === $search ? 90
                : (str_starts_with($literal, $search) ? 80
                    : (str_starts_with($name, $search) ? 70
                        : (str_contains($name, $search) ? 50 : 20))));

        return [
            'id' => $id,
            'type' => $type,
            'title' => $title,
            'subtitle' => $subtitle,
            'snippet' => $snippet,
            'href' => $href,
            'updated_at' => $updatedAt?->toISOString(),
            'meta' => $meta,
            '_score' => $score,
        ];
    }

    private function excerpt(?string $value, string $needle): ?string
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
        if ($plain === '') {
            return null;
        }
        $position = mb_stripos($plain, $needle);
        $start = $position === false ? 0 : max(0, $position - 70);
        $excerpt = mb_substr($plain, $start, 220);

        return ($start > 0 ? '…' : '').$excerpt.(mb_strlen($plain) > $start + 220 ? '…' : '');
    }
}
