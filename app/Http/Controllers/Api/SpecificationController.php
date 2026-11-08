<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SpecificationActionRequest;
use App\Http\Requests\Api\SpecificationCompositionRequest;
use App\Http\Requests\Api\SpecificationItemRequest;
use App\Http\Requests\Api\SpecificationRequest;
use App\Http\Requests\Api\SpecificationTaskRequest;
use App\Http\Resources\SpecificationResource;
use App\Http\Resources\TaskResource;
use App\Models\Comment;
use App\Models\Scope;
use App\Models\Specification;
use App\Models\SpecificationItem;
use App\Models\SpecificationRevision;
use App\Models\User;
use App\Services\ContractorAccessService;
use App\Services\ContractorContext;
use App\Services\SpecificationExport;
use App\Services\SpecificationService;
use App\Services\TaskKeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SpecificationController extends Controller
{
    public function __construct(private readonly SpecificationService $service, private readonly ContractorAccessService $access, private readonly ContractorContext $context) {}

    public function index(Request $request, Scope $scope): AnonymousResourceCollection
    {
        $query = $this->service->visible($scope, $this->context->actor($request));
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:255'], 'project_id' => ['nullable', 'ulid'], 'status' => ['nullable', 'in:draft,approved'], 'page' => ['nullable', 'integer', 'min:1']]);
        if (! empty($filters['q'])) {
            $query->where('title', 'like', '%'.$filters['q'].'%');
        }
        foreach (['project_id', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        return SpecificationResource::collection($query->with(['project:id,title,key,color', 'creator:id,name'])
            ->withCount(['items', 'items as requirements_count' => fn ($q) => $q->where('kind', 'requirement'),
                'items as accepted_count' => fn ($q) => $q->where('kind', 'requirement')->where('acceptance_status', 'accepted')])
            ->latest('updated_at')->orderByDesc('id')->paginate(30));
    }

    public function options(Request $request, Scope $scope): JsonResponse
    {
        $actor = $this->context->actor($request);
        $people = User::query()->where('status', 'active')->where('is_active', true)->where(function ($query) use ($scope): void {
            $query->whereKey($scope->owner_id)->orWhereHas('scopeMemberships', fn ($members) => $members->where('scope_id', $scope->id)->where('is_active', true));
        })->orderBy('name')->get(['id', 'name', 'type', 'profile']);

        return response()->json(['data' => [
            'projects' => $this->access->constrainProjects($scope->projects()->getQuery(), $actor, $scope)->orderBy('sort_order')->get(['id', 'key', 'title', 'color']),
            'people' => $people->map(fn ($person) => ['id' => $person->id, 'name' => $person->name, 'type' => $person->type, 'avatar' => $person->profile['avatar'] ?? null]),
            'can_create' => $this->access->allows($actor, $scope, 'specifier.create'),
        ]]);
    }

    public function store(SpecificationRequest $request, Scope $scope): SpecificationResource
    {
        return new SpecificationResource($this->service->create($request, $scope, $request->validated()));
    }

    public function show(Request $request, Scope $scope, Specification $specification): SpecificationResource
    {
        $this->service->authorize($request, $scope, $specification);

        return new SpecificationResource($specification);
    }

    public function update(SpecificationRequest $request, Scope $scope, Specification $specification): SpecificationResource
    {
        return new SpecificationResource($this->service->update($request, $scope, $specification, $request->validated()));
    }

    public function storeItem(SpecificationItemRequest $request, Scope $scope, Specification $specification): JsonResponse
    {
        return (new SpecificationResource($this->service->saveItem($request, $scope, $specification, null, $request->validated())))->response()->setStatusCode(201);
    }

    public function updateItem(SpecificationItemRequest $request, Scope $scope, Specification $specification, SpecificationItem $item): SpecificationResource
    {
        return new SpecificationResource($this->service->saveItem($request, $scope, $specification, $item, $request->validated()));
    }

    public function destroyItem(SpecificationActionRequest $request, Scope $scope, Specification $specification, SpecificationItem $item): SpecificationResource
    {
        return new SpecificationResource($this->service->deleteItem($request, $scope, $specification, $item, $request->validated()));
    }

    public function reorder(SpecificationActionRequest $request, Scope $scope, Specification $specification): SpecificationResource
    {
        return new SpecificationResource($this->service->reorder($request, $scope, $specification, $request->validated()));
    }

    public function replaceComposition(SpecificationCompositionRequest $request, Scope $scope, Specification $specification): SpecificationResource
    {
        return new SpecificationResource($this->service->replaceComposition($request, $scope, $specification, $request->validated()));
    }

    public function approve(SpecificationActionRequest $request, Scope $scope, Specification $specification): SpecificationResource
    {
        return new SpecificationResource($this->service->approve($request, $scope, $specification, $request->validated()));
    }

    public function revise(SpecificationActionRequest $request, Scope $scope, Specification $specification): SpecificationResource
    {
        return new SpecificationResource($this->service->approve($request, $scope, $specification, $request->validated(), true));
    }

    public function version(Request $request, Scope $scope, Specification $specification, SpecificationRevision $version): JsonResponse
    {
        $this->service->authorize($request, $scope, $specification);
        abort_unless($version->specification_id === $specification->id, 404);

        return response()->json(['data' => $version->only(['id', 'version', 'snapshot', 'content_hash', 'created_at'])]);
    }

    public function export(Request $request, Scope $scope, Specification $specification, string $format, SpecificationExport $export): StreamedResponse
    {
        return $export->download($request, $scope, $specification, $format);
    }

    public function exportVersion(Request $request, Scope $scope, Specification $specification, SpecificationRevision $version, string $format, SpecificationExport $export): StreamedResponse
    {
        return $export->download($request, $scope, $specification, $format, $version);
    }

    public function candidates(SpecificationActionRequest $request, Scope $scope, Specification $specification): AnonymousResourceCollection
    {
        $actor = $this->service->authorize($request, $scope, $specification);
        abort_unless($this->access->allows($actor, $scope, 'task.view') && $scope->moduleEnabled('tasker'), 403);
        $query = $this->access->constrainTasks($scope->tasks()->getQuery(), $actor, $scope)->where('project_id', $specification->project_id);
        if ($request->filled('q')) {
            $q = $request->validated('q');
            $query->where(fn ($rows) => $rows->where('title', 'like', '%'.$q.'%')->orWhere('task_key', 'like', '%'.$q.'%'));
        }

        return TaskResource::collection($query->with(['project:id,key,title,color', 'creator:id,name', 'assignee:id,name,type'])->orderByDesc('id')->paginate(30));
    }

    public function linkTask(SpecificationActionRequest $request, Scope $scope, Specification $specification, SpecificationItem $item): SpecificationResource
    {
        return new SpecificationResource($this->service->linkTask($request, $scope, $specification, $item, $request->validated()));
    }

    public function deriveTask(SpecificationTaskRequest $request, Scope $scope, Specification $specification, SpecificationItem $item, TaskController $tasks, TaskKeyService $keys): JsonResponse
    {
        $result = $this->service->deriveTask($request, $scope, $specification, $item, $tasks, $keys);

        return response()->json(['data' => ['specification' => (new SpecificationResource($result['document']))->resolve($request),
            'task' => (new TaskResource($result['task']->loadMissing(['project:id,key,title,color', 'creator:id,name', 'assignee:id,name,type'])))->resolve($request)]]);
    }

    public function comments(Request $request, Scope $scope, Specification $specification, SpecificationItem $item): JsonResponse
    {
        $this->service->authorize($request, $scope, $specification);
        abort_unless($item->specification_id === $specification->id, 404);
        $rows = Comment::query()->where('scope_id', $scope->id)->where('commentable_type', 'specification_item')->where('commentable_id', $item->id)
            ->with('creator:id,name,profile')->orderByDesc('created_at')->orderByDesc('id')->paginate(30);

        return response()->json(['data' => $rows->getCollection()->map(fn ($comment) => [
            ...$comment->only(['id', 'content', 'parent_id', 'created_at', 'created_by']),
            'creator' => $comment->creator ? ['id' => $comment->creator->id, 'name' => $comment->creator->name, 'avatar' => $comment->creator->profile['avatar'] ?? null] : null,
            'can_delete' => $comment->created_by === $this->context->actor($request)->id || $this->service->manager($this->context->actor($request), $scope, $specification),
        ]), 'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function storeComment(SpecificationActionRequest $request, Scope $scope, Specification $specification, SpecificationItem $item): SpecificationResource
    {
        abort_unless($request->filled('content'), 422, 'Укажите текст комментария.');

        return new SpecificationResource($this->service->comment($request, $scope, $specification, $item, $request->validated()));
    }

    public function destroyComment(SpecificationActionRequest $request, Scope $scope, Specification $specification, SpecificationItem $item, Comment $comment): SpecificationResource
    {
        return new SpecificationResource($this->service->mutate($request, $scope, $specification, $request->validated(), function ($locked) use ($request, $scope, $item, $comment): void {
            abort_unless($item->specification_id === $locked->id && $comment->scope_id === $scope->id && $comment->commentable_type === 'specification_item' && $comment->commentable_id === $item->id, 404);
            $actor = $this->context->actor($request);
            abort_unless($comment->created_by === $actor->id || $this->service->manager($actor, $scope, $locked), 403);
            Comment::query()->where('parent_id', $comment->id)->delete();
            $comment->delete();
            $this->service->audit($request, $scope, $item, 'specifier.comment_deleted', ['comment_id' => $comment->id], null);
        }));
    }

    public function destroy(SpecificationActionRequest $request, Scope $scope, Specification $specification): Response
    {
        $this->service->mutate($request, $scope, $specification, $request->validated(), function ($locked) use ($request, $scope): void {
            abort_unless($this->service->manager($this->context->actor($request), $scope, $locked), 403);
            $locked->delete();
            $this->service->audit($request, $scope, $locked, 'specifier.deleted', ['title' => $locked->title], null);
        });

        return response()->noContent();
    }
}
