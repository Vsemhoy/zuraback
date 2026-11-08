<?php

namespace App\Services;

use App\Http\Controllers\Api\TaskController;
use App\Http\Requests\Api\SpecificationTaskRequest;
use App\Models\ActivityLog;
use App\Models\Comment;
use App\Models\Scope;
use App\Models\Specification;
use App\Models\SpecificationItem;
use App\Models\SpecificationTaskLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SpecificationService
{
    public function __construct(private readonly ContractorAccessService $access, private readonly ContractorContext $context, private readonly SpecificationComposition $composition) {}

    public function visible(Scope $scope, User $actor): Builder
    {
        $query = Specification::query()->where('scope_id', $scope->id);
        if (! $this->access->allows($actor, $scope, 'specifier.view')) {
            return $query->whereRaw('1 = 0');
        }
        $projects = $this->access->constrainProjects($scope->projects()->getQuery(), $actor, $scope)->select('projects.id');

        return $query->where(fn (Builder $rows) => $rows->where('visibility', 'scope')->orWhere('created_by', $actor->id))
            ->where(function (Builder $rows) use ($projects, $actor, $scope): void {
                $rows->whereIn('project_id', $projects);
                if ($this->access->canAccessUnprojected($actor, $scope)) {
                    $rows->orWhereNull('project_id');
                }
            });
    }

    public function authorize(Request $request, Scope $scope, Specification $document): User
    {
        $actor = $this->context->actor($request);
        abort_unless($document->scope_id === $scope->id && $this->visible($scope, $actor)->whereKey($document->id)->exists(), 404);

        return $actor;
    }

    public function manager(User $actor, Scope $scope, Specification $document): bool
    {
        return $actor->id === $document->created_by || $actor->id === $scope->owner_id || $this->access->allows($actor, $scope, 'contractor.manage');
    }

    public function canWrite(User $actor, Scope $scope, Specification $document, ?SpecificationItem $item = null): bool
    {
        return $this->access->allows($actor, $scope, 'specifier.update') && ($this->manager($actor, $scope, $document) || $item?->responsible_id === $actor->id);
    }

    public function create(Request $request, Scope $scope, array $data): Specification
    {
        $actor = $this->context->actor($request);
        $this->project($scope, $actor, $data['project_id'] ?? null);

        return DB::transaction(function () use ($request, $scope, $actor, $data): Specification {
            Scope::query()->lockForUpdate()->findOrFail($scope->id);
            $document = Specification::query()->create([
                ...Arr::only($data, ['title', 'description', 'project_id', 'visibility']),
                'scope_id' => $scope->id, 'created_by' => $actor->id,
                'number' => ((int) Specification::withTrashed()->where('scope_id', $scope->id)->max('number')) + 1,
            ]);
            $this->audit($request, $scope, $document, 'specifier.created', null, $document->toArray());

            return $document;
        });
    }

    public function mutate(Request $request, Scope $scope, Specification $document, array $data, callable $operation): Specification
    {
        $this->authorize($request, $scope, $document);

        return DB::transaction(function () use ($document, $data, $operation): Specification {
            $locked = Specification::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($locked->revision === (int) $data['revision'], 409, 'Документ изменился. Обновите данные и повторите действие, сохранив свои правки.');
            $operation($locked);
            $locked->increment('revision');

            return $locked->trashed() ? $locked : $locked->fresh();
        });
    }

    public function update(Request $request, Scope $scope, Specification $document, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $data): void {
            $actor = $this->context->actor($request);
            abort_unless($this->canWrite($actor, $scope, $locked), 403);
            $this->draft($locked);
            $patch = Arr::only($data, ['title', 'description', 'project_id', 'visibility']);
            if (array_key_exists('project_id', $patch)) {
                $this->project($scope, $actor, $patch['project_id']);
                if ($patch['project_id'] !== $locked->project_id && $locked->items()->exists()) {
                    throw ValidationException::withMessages(['project_id' => 'Проект документа с пунктами нельзя менять. Создайте отдельную спецификацию.']);
                }
            }
            $before = $locked->only(array_keys($patch));
            $locked->update($patch);
            $this->audit($request, $scope, $locked, 'specifier.updated', $before, $patch);
        });
    }

    public function saveItem(Request $request, Scope $scope, Specification $document, ?SpecificationItem $item, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $item, $data): void {
            $actor = $this->context->actor($request);
            if ($item) {
                abort_unless($item->specification_id === $locked->id, 404);
                $item = $locked->items()->findOrFail($item->id);
            }
            $patch = Arr::except($data, ['revision', 'master_id', 'subpoints_group_id']);
            $reviewOnly = $item && array_diff(array_keys($patch), ['agreement_status', 'acceptance_status', 'acceptance_note']) === [];
            abort_unless($this->canWrite($actor, $scope, $locked, $item) || ($reviewOnly && $this->access->allows($actor, $scope, 'specifier.approve')), 403);
            $structural = ['title', 'kind', 'content', 'acceptance_criteria', 'parent_id', 'sort_order'];
            $previousBlocks = $item?->blocks ?? [];
            $blocksChanged = array_key_exists('blocks', $patch) && $previousBlocks !== $patch['blocks'];
            $contentChanged = ! $item || collect($structural)->contains(fn (string $field): bool => array_key_exists($field, $patch) && $item->getAttribute($field) !== $patch[$field])
                || ($blocksChanged && $this->composition->pointContentBlocks($previousBlocks) !== $this->composition->pointContentBlocks($patch['blocks']));
            if ($contentChanged || $blocksChanged) {
                $this->draft($locked);
            }
            if ($blocksChanged) {
                $this->composition->validatePointGroups($locked, $item, $patch['blocks']);
            }
            if ($contentChanged) {
                if ($item && (array_key_exists('parent_id', $patch) || array_key_exists('sort_order', $patch))) {
                    abort_unless($this->manager($actor, $scope, $locked), 403);
                }
                $this->assertParent($locked, $item?->id, array_key_exists('parent_id', $patch) ? $patch['parent_id'] : $item?->parent_id);
            }
            if (array_key_exists('responsible_id', $patch)) {
                abort_unless($this->manager($actor, $scope, $locked), 403);
                $this->responsible($scope, $locked, $patch['responsible_id']);
            }
            if (array_key_exists('agreement_status', $patch) || array_key_exists('acceptance_status', $patch) || array_key_exists('acceptance_note', $patch)) {
                abort_unless($this->access->allows($actor, $scope, 'specifier.approve'), 403);
            }
            if (($patch['acceptance_status'] ?? null) === 'accepted') {
                if ($contentChanged || ($item?->kind ?? $patch['kind'] ?? 'requirement') !== 'requirement' || trim((string) ($patch['acceptance_note'] ?? '')) === '') {
                    throw ValidationException::withMessages(['acceptance_status' => 'Принимайте сохранённую редакцию требования отдельным действием и укажите основание проверки.']);
                }
                $patch += ['accepted_by' => $actor->id, 'accepted_at' => now(), 'accepted_revision' => $item->content_revision];
            } elseif (array_key_exists('acceptance_status', $patch)) {
                $patch += ['accepted_by' => null, 'accepted_at' => null, 'accepted_revision' => null];
            }
            if ($contentChanged) {
                $patch = [...$patch, 'content_revision' => ($item?->content_revision ?? 0) + 1, 'agreement_status' => 'draft',
                    'acceptance_status' => 'unchecked', 'acceptance_note' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_revision' => null];
            }
            $before = $item?->toArray();
            if ($item) {
                $previousParent = $item->parent_id;
                $item->update($patch);
                if ($previousParent !== null && $previousParent !== $item->parent_id) {
                    $this->composition->forgetPointPlacements($locked, [$previousParent => [$item->id]]);
                }
            } else {
                abort_unless($this->manager($actor, $scope, $locked), 403);
                $item = $locked->items()->create([...$patch, 'number' => $locked->next_item_number,
                    'sort_order' => $patch['sort_order'] ?? (((int) $locked->items()->max('sort_order')) + 1000)]);
                $locked->increment('next_item_number');
                $this->composition->placeNew($locked, $item, $data['master_id'] ?? null);
                if (isset($data['subpoints_group_id'])) {
                    $this->composition->placeNewSubpoint($locked, $item, $data['subpoints_group_id']);
                }
            }
            $this->audit($request, $scope, $item, $before ? 'specifier.item_updated' : 'specifier.item_created', $before, $item->toArray());
        });
    }

    public function reorder(Request $request, Scope $scope, Specification $document, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $data): void {
            abort_unless($this->canWrite($this->context->actor($request), $scope, $locked), 403);
            $this->draft($locked);
            $items = $locked->items()->get()->keyBy('id');
            $submitted = collect($data['items'] ?? []);
            if ($items->keys()->sort()->values()->all() !== $submitted->pluck('id')->sort()->values()->all()) {
                throw ValidationException::withMessages(['items' => 'Передайте все текущие пункты документа ровно один раз.']);
            }
            $parents = $submitted->pluck('parent_id', 'id')->all();
            foreach ($parents as $id => $parent) {
                $seen = [$id => true];
                while ($parent !== null) {
                    if (! array_key_exists($parent, $parents) || isset($seen[$parent])) {
                        throw ValidationException::withMessages(['items' => 'Дерево не может содержать циклы или чужие пункты.']);
                    }
                    $seen[$parent] = true;
                    $parent = $parents[$parent];
                }
            }
            $before = $items->map->only(['id', 'parent_id', 'sort_order'])->values()->all();
            $leftParents = [];
            foreach ($submitted as $row) {
                $item = $items[$row['id']];
                if ($item->parent_id !== null && $item->parent_id !== $row['parent_id']) {
                    $leftParents[$item->parent_id][] = $item->id;
                }
                $item->update(Arr::only($row, ['parent_id', 'sort_order']));
            }
            $this->composition->forgetPointPlacements($locked, $leftParents);
            $this->composition->reflectOutlineOrder($locked, $items);
            $this->audit($request, $scope, $locked, 'specifier.outline_reordered', $before, $submitted->all());
        });
    }

    public function replaceComposition(Request $request, Scope $scope, Specification $document, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $data): void {
            abort_unless($this->canWrite($this->context->actor($request), $scope, $locked), 403);
            $this->draft($locked);
            $before = $locked->composition;
            $this->composition->replace($locked, $data['composition']);
            $this->audit($request, $scope, $locked, 'specifier.composition_updated', ['composition' => $before], ['composition' => $locked->composition]);
        });
    }

    public function approve(Request $request, Scope $scope, Specification $document, array $data, bool $reopen = false): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $reopen): void {
            $actor = $this->context->actor($request);
            abort_unless($this->manager($actor, $scope, $locked) && $this->access->allows($actor, $scope, 'specifier.approve'), 403);
            if ($reopen) {
                abort_unless($locked->status === 'approved', 422, 'Документ уже находится в черновике.');
                $locked->update(['status' => 'draft']);
                $this->audit($request, $scope, $locked, 'specifier.draft_opened', null, ['status' => 'draft']);

                return;
            }
            $this->draft($locked);
            abort_unless($locked->items()->exists(), 422, 'Добавьте хотя бы один пункт перед утверждением.');
            $locked->items()->update(['agreement_status' => 'agreed']);
            $items = $locked->items()->orderBy('sort_order')->orderBy('id')->get();
            $snapshot = ['format' => 'zuratax-specifier', 'format_version' => 2,
                'document' => $locked->only(['id', 'number', 'title', 'description', 'project_id', 'revision']),
                'composition' => $this->composition->read($locked, $items),
                'items' => $items->map->only([
                    'id', 'number', 'parent_id', 'sort_order', 'kind', 'title', 'content', 'blocks', 'acceptance_criteria', 'content_revision', 'agreement_status',
                ])->values()->all()];
            $version = ((int) $locked->revisions()->max('version')) + 1;
            $revision = $locked->revisions()->create(['created_by' => $actor->id, 'version' => $version, 'snapshot' => $snapshot,
                'content_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))]);
            $locked->update(['status' => 'approved']);
            $this->audit($request, $scope, $locked, 'specifier.approved', null, ['version' => $version, 'snapshot_id' => $revision->id]);
        });
    }

    public function deleteItem(Request $request, Scope $scope, Specification $document, SpecificationItem $item, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $item): void {
            abort_unless($item->specification_id === $locked->id, 404);
            abort_unless($this->canWrite($this->context->actor($request), $scope, $locked), 403);
            $this->draft($locked);
            $ids = collect([$item->id]);
            $rows = $locked->items()->get(['id', 'parent_id']);
            $previousParent = $rows->firstWhere('id', $item->id)?->parent_id;
            do {
                $count = $ids->count();
                $ids = $ids->merge($rows->whereIn('parent_id', $ids)->pluck('id'))->unique();
            } while ($count !== $ids->count());
            $locked->items()->whereIn('id', $ids)->delete();
            $this->composition->forget($locked, $ids->values()->all());
            if ($previousParent !== null) {
                $this->composition->forgetPointPlacements($locked, [$previousParent => [$item->id]]);
            }
            $this->audit($request, $scope, $locked, 'specifier.branch_deleted', ['item_ids' => $ids->values()->all()], null);
        });
    }

    public function linkTask(Request $request, Scope $scope, Specification $document, SpecificationItem $item, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $item, $data): void {
            $actor = $this->context->actor($request);
            abort_unless($item->specification_id === $locked->id, 404);
            abort_unless($this->canWrite($actor, $scope, $locked, $item), 403);
            $task = $scope->tasks()->findOrFail($data['task_id'] ?? '');
            abort_unless($this->access->canAccessTask($actor, $scope, $task), 404);
            abort_unless($task->project_id === $locked->project_id, 422, 'Задача должна принадлежать проекту спецификации.');
            $item->taskLinks()->firstOrCreate(['task_id' => $task->id], ['created_by' => $actor->id]);
            $this->audit($request, $scope, $item, 'specifier.task_linked', null, ['task_id' => $task->id]);
        });
    }

    public function deriveTask(SpecificationTaskRequest $request, Scope $scope, Specification $document, SpecificationItem $item, TaskController $tasks, TaskKeyService $keys): array
    {
        $actor = $this->authorize($request, $scope, $document);
        abort_unless($item->specification_id === $document->id, 404);
        abort_unless($this->canWrite($actor, $scope, $document, $item) && $this->access->allows($actor, $scope, 'task.create') && $this->access->allows($actor, $scope, 'task.view') && $scope->moduleEnabled('tasker'), 403);
        $data = $request->validated();
        abort_unless(($data['project_id'] ?? null) === $document->project_id, 422, 'Новая задача наследует проект спецификации.');
        $payload = Arr::except($data, ['revision', 'idempotency_key']);
        ksort($payload);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $scope, $document, $item, $actor, $data, $hash, $tasks, $keys): array {
            $locked = Specification::query()->lockForUpdate()->findOrFail($document->id);
            $previous = $item->taskLinks()->where('idempotency_key', $data['idempotency_key'])->first();
            if ($previous) {
                abort_unless($previous->created_by === $actor->id && $previous->payload_hash === $hash, 409, 'Ключ повтора уже использован для другого задания.');
                $task = $scope->tasks()->findOrFail($previous->task_id);
                abort_unless($this->access->canAccessTask($actor, $scope, $task), 404);

                return ['document' => $locked, 'task' => $task];
            }
            abort_unless($locked->revision === (int) $data['revision'], 409, 'Документ изменился. Обновите данные перед созданием задачи.');
            $task = $tasks->store($request, $scope, $keys)->resource;
            $item->taskLinks()->create(['task_id' => $task->id, 'created_by' => $actor->id, 'idempotency_key' => $data['idempotency_key'], 'payload_hash' => $hash]);
            $locked->increment('revision');
            $this->audit($request, $scope, $item, 'specifier.task_derived', null, ['task_id' => $task->id, 'content_revision' => $item->content_revision]);

            return ['document' => $locked->fresh(), 'task' => $task];
        });
    }

    public function present(Request $request, Scope $scope, Specification $document): array
    {
        $actor = $this->authorize($request, $scope, $document);
        $document->loadMissing(['creator:id,name', 'project:id,title,key,color', 'items.responsible:id,name,type,profile', 'items.taskLinks.task.project']);
        $write = $this->canWrite($actor, $scope, $document);
        $approve = $this->access->allows($actor, $scope, 'specifier.approve');
        $taskView = $scope->moduleEnabled('tasker') && $this->access->allows($actor, $scope, 'task.view');
        $items = $document->items->sortBy([['sort_order', 'asc'], ['id', 'asc']])->map(function (SpecificationItem $item) use ($actor, $scope, $document): array {
            $tasks = $item->taskLinks->filter(fn (SpecificationTaskLink $link): bool => $link->task && $this->access->canAccessTask($actor, $scope, $link->task))
                ->map(fn (SpecificationTaskLink $link): array => $link->task->only(['id', 'task_key', 'title', 'status']))->values()->all();

            return [...$item->only(['id', 'number', 'parent_id', 'kind', 'title', 'content', 'blocks', 'sort_order', 'acceptance_criteria', 'responsible_id', 'agreement_status', 'implementation_status', 'acceptance_status', 'acceptance_note', 'content_revision', 'accepted_revision', 'accepted_by', 'accepted_at']),
                'responsible' => $item->responsible ? ['id' => $item->responsible->id, 'name' => $item->responsible->name, 'type' => $item->responsible->type, 'avatar' => $item->responsible->profile['avatar'] ?? null] : null,
                'can_write' => $this->canWrite($actor, $scope, $document, $item), 'tasks' => $tasks];
        })->values()->all();
        $requirements = collect($items)->where('kind', 'requirement');

        return [...$document->only(['id', 'scope_id', 'project_id', 'created_by', 'title', 'description', 'visibility', 'status', 'revision', 'updated_at']),
            'code' => 'SPC-'.$document->number, 'creator' => $document->creator?->only(['id', 'name']), 'project' => $document->project?->only(['id', 'title', 'key', 'color']),
            'can_write' => $write, 'can_approve' => $approve && $this->manager($actor, $scope, $document),
            'can_review' => $approve && $this->access->allows($actor, $scope, 'specifier.update'),
            'can_link_tasks' => $taskView, 'can_derive_tasks' => $taskView && $this->access->allows($actor, $scope, 'task.create'),
            'can_delete' => $this->manager($actor, $scope, $document) && $this->access->allows($actor, $scope, 'specifier.delete'),
            'items' => $items, 'composition' => $this->composition->read($document, $document->items),
            'summary' => ['requirements' => $requirements->count(), 'accepted' => $requirements->where('acceptance_status', 'accepted')->count()],
            'revisions' => $document->revisions()->with('creator:id,name')->latest('version')->get(['id', 'specification_id', 'created_by', 'version', 'content_hash', 'created_at'])->map(fn ($row) => [...$row->only(['id', 'version', 'content_hash', 'created_at']), 'creator' => $row->creator?->only(['id', 'name'])])->all()];
    }

    public function comment(Request $request, Scope $scope, Specification $document, SpecificationItem $item, array $data): Specification
    {
        return $this->mutate($request, $scope, $document, $data, function (Specification $locked) use ($request, $scope, $item, $data): void {
            abort_unless($item->specification_id === $locked->id, 404);
            $parent = null;
            if (! empty($data['parent_id'])) {
                $parent = Comment::query()->where('scope_id', $scope->id)->where('commentable_type', 'specification_item')->where('commentable_id', $item->id)->findOrFail($data['parent_id']);
                abort_if($parent->parent_id !== null, 422, 'Доступен только один уровень ответов.');
            }
            $comment = Comment::query()->create(['scope_id' => $scope->id, 'commentable_type' => 'specification_item', 'commentable_id' => $item->id,
                'created_by' => $this->context->actor($request)->id, 'parent_id' => $parent?->id, 'content' => $data['content']]);
            $this->audit($request, $scope, $item, 'specifier.comment_created', null, ['comment_id' => $comment->id]);
        });
    }

    public function audit(Request $request, Scope $scope, Specification|SpecificationItem $subject, string $action, ?array $before, ?array $after): void
    {
        ActivityLog::query()->create(['scope_id' => $scope->id, 'actor_id' => $this->context->actor($request)->id,
            'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->id, 'action' => $action, 'before' => $before, 'after' => $after,
            'context' => $this->context->auditMetadata($request), 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }

    private function project(Scope $scope, User $actor, ?string $id): void
    {
        if ($id === null) {
            abort_unless($this->access->canAccessUnprojected($actor, $scope), 403, 'Нет доступа к документам без проекта.');

            return;
        }
        $project = $scope->projects()->findOrFail($id);
        abort_unless($this->access->canAccessProject($actor, $scope, $project, 'specifier.view'), 403);
    }

    private function responsible(Scope $scope, Specification $document, ?string $id): void
    {
        if ($id === null) {
            return;
        }
        $person = User::query()->where('is_active', true)->where('status', 'active')->find($id);
        $member = $person && ($scope->owner_id === $person->id || $scope->members()->where('user_id', $person->id)->where('is_active', true)->exists());
        if (! $member || ! $this->visible($scope, $person)->whereKey($document->id)->exists()) {
            throw ValidationException::withMessages(['responsible_id' => 'Ответственный должен быть активным участником с доступом к этой спецификации.']);
        }
    }

    private function assertParent(Specification $document, ?string $itemId, ?string $parentId): void
    {
        $seen = $itemId ? [$itemId => true] : [];
        while ($parentId !== null) {
            if (isset($seen[$parentId])) {
                throw ValidationException::withMessages(['parent_id' => 'Пункт нельзя вложить в себя или своего потомка.']);
            }
            $seen[$parentId] = true;
            $parent = $document->items()->find($parentId);
            if (! $parent) {
                throw ValidationException::withMessages(['parent_id' => 'Родитель должен быть действующим пунктом этой спецификации.']);
            }
            $parentId = $parent->parent_id;
        }
    }

    private function draft(Specification $document): void
    {
        abort_unless($document->status === 'draft', 422, 'Утверждённый документ защищён. Сначала откройте новую редакцию.');
    }
}
