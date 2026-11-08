<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Project;
use App\Models\Scope;
use App\Models\ScopeMember;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class ContractorAccessService
{
    public const ABILITIES = [
        'specifier.view', 'specifier.create', 'specifier.update', 'specifier.delete', 'specifier.approve',
        'fact.view', 'fact.write', 'fact.reveal', 'contact.view', 'contact.write',
        'contractor.manage',
        'contractor.delete',
        'agent.manage_own',
        'task.view',
        'task.create',
        'task.update',
        'task.delete',
        'task.assign',
        'book.view',
        'book.create',
        'book.update',
        'book.delete',
        'project.delete',
        'report.view',
        'report.write',
        'equip.view',
        'equip.create',
        'equip.update',
        'equip.assign',
        'equip.compose',
        'equip.state',
        'equip.ownership',
        'equip.types',
        'equip.access_all',
        'ledger.view',
        'ledger.write',
        'ledger.manage',
    ];

    /** @var array<string, array<int, string>> */
    private const ROLE_ABILITIES = [
        'admin' => self::ABILITIES,
        'member' => ['fact.view', 'fact.write', 'fact.reveal', 'contact.view', 'contact.write', 'equip.view', 'agent.manage_own', 'task.view', 'task.create', 'task.update', 'task.assign', 'report.view', 'report.write'],
        'observer' => ['fact.view', 'contact.view', 'equip.view', 'task.view', 'report.view'],
    ];

    public function allows(User $user, Scope $scope, string $ability, ?Project $project = null): bool
    {
        if (str_starts_with($ability, 'specifier.') && ! $scope->moduleEnabled('specifier')) {
            return false;
        }
        if ((str_starts_with($ability, 'fact.') && ! $scope->moduleEnabled('factor')) || (str_starts_with($ability, 'contact.') && ! $scope->moduleEnabled('contactor'))) {
            return false;
        }
        if (str_starts_with($ability, 'ledger.') && ! $scope->moduleEnabled('ledger')) {
            return false;
        }
        if (str_starts_with($ability, 'equip.') && ! $scope->moduleEnabled('equip')) {
            return false;
        }

        if (! $user->is_active || $user->status !== 'active') {
            return false;
        }

        if ($user->isAgent() && $user->currentAccessToken() !== null && ! $user->tokenCan($ability)) {
            return false;
        }

        if ($scope->owner_id === $user->id) {
            return true;
        }

        $membership = $this->membership($user, $scope);

        if ($membership === null || $this->isDenied($membership->permissions, $ability)) {
            return false;
        }

        $allowed = $this->isAllowed($membership->permissions, $ability)
            || in_array($ability, self::ROLE_ABILITIES[$membership->role] ?? [], true);

        if (! $allowed || $project === null) {
            return $allowed;
        }

        if ($project->scope_id !== $scope->id || $membership->project_access_mode === 'none') {
            return false;
        }

        if ($project->created_by === $user->id) {
            return true;
        }

        if ($membership->project_access_mode === 'all') {
            return true;
        }

        if ($membership->department_id && ($project->department_id === $membership->department_id || $project->departments()->whereKey($membership->department_id)->exists())) {
            return true;
        }

        $projectMembership = $project->members()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ($projectMembership === null || $this->isDenied($projectMembership->permissions, $ability)) {
            return false;
        }

        return $this->isAllowed($projectMembership->permissions, $ability) || $allowed;
    }

    public function membership(User $user, Scope $scope): ?ScopeMember
    {
        return $scope->members()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();
    }

    public function canAccessUnprojected(User $user, Scope $scope): bool
    {
        if ($scope->owner_id === $user->id) {
            return true;
        }

        return $this->membership($user, $scope)?->project_access_mode === 'all';
    }

    public function canAccessProject(User $user, Scope $scope, Project $project, string $ability = 'task.view'): bool
    {
        return $project->scope_id === $scope->id
            && ($project->visibility !== 'private' || $project->created_by === $user->id || $scope->owner_id === $user->id)
            && $this->allows($user, $scope, $ability, $project);
    }

    public function canAccessTask(User $user, Scope $scope, Task $task, string $ability = 'task.view'): bool
    {
        if (! $scope->moduleEnabled('tasker') || $task->scope_id !== $scope->id || ! $this->allows($user, $scope, $ability)) {
            return false;
        }

        if ($task->department_id && in_array($ability, ['task.view', 'task.update', 'task.assign'], true)
            && ($task->created_by === $user->id || $task->assignee_id === $user->id || $this->membership($user, $scope)?->department_id === $task->department_id)) {
            return true;
        }

        if ($task->project_id === null) {
            return $this->canAccessUnprojected($user, $scope);
        }

        $project = $task->relationLoaded('project')
            ? $task->project
            : Project::query()->find($task->project_id);

        return $project !== null && $this->canAccessProject($user, $scope, $project, $ability);
    }

    public function canManageContractor(User $user, Scope $scope, User $contractor): bool
    {
        if ($this->allows($user, $scope, 'contractor.manage')) {
            return true;
        }

        return $this->allows($user, $scope, 'agent.manage_own')
            && $contractor->isAgent()
            && $contractor->created_by === $user->id
            && $scope->members()->where('user_id', $contractor->id)->where('is_active', true)->exists();
    }

    /** @return array<int, string> */
    public function delegableAbilities(User $user, Scope $scope): array
    {
        return array_values(array_filter(
            self::ABILITIES,
            fn (string $ability): bool => ! in_array($ability, ['contractor.manage', 'agent.manage_own'], true)
                && $this->allows($user, $scope, $ability),
        ));
    }

    /** @param Builder<Project> $query */
    public function constrainProjects(Builder $query, User $user, Scope $scope): Builder
    {
        if ($scope->owner_id === $user->id) {
            return $query;
        }

        $membership = $this->membership($user, $scope);

        if ($membership === null || $membership->project_access_mode === 'none') {
            return $query->whereRaw('1 = 0');
        }

        if ($membership->project_access_mode === 'restricted') {
            $query->where(fn (Builder $projects): Builder => $projects
                ->where('created_by', $user->id)
                ->when($membership->department_id, fn (Builder $departments, string $id) => $departments->orWhere('department_id', $id)->orWhereHas('departments', fn (Builder $items) => $items->whereKey($id)))
                ->orWhereHas('members', fn (Builder $members): Builder => $members
                    ->where('user_id', $user->id)
                    ->where('is_active', true)));
        }

        return $query->where(fn (Builder $projects): Builder => $projects
            ->where('visibility', '!=', 'private')
            ->orWhere('created_by', $user->id));
    }

    /** @param Builder<Task> $query */
    public function constrainTasks(Builder $query, User $user, Scope $scope): Builder
    {
        if (! $scope->moduleEnabled('tasker')) {
            return $query->whereRaw('1 = 0');
        }
        if ($scope->owner_id === $user->id) {
            return $query;
        }
        $membership = $this->membership($user, $scope);
        if (! $membership || ! $this->allows($user, $scope, 'task.view')) {
            return $query->whereRaw('1 = 0');
        }
        $projectIds = $this->constrainProjects($scope->projects()->getQuery(), $user, $scope)->select('projects.id');

        return $query->where(function (Builder $tasks) use ($projectIds, $membership, $user): void {
            $tasks->whereIn('project_id', $projectIds);
            if ($membership->project_access_mode === 'all') {
                $tasks->orWhereNull('project_id');
            }
            $tasks->orWhere(fn (Builder $routed) => $routed->whereNotNull('department_id')->where(function (Builder $people) use ($membership, $user): void {
                $people->where('created_by', $user->id)->orWhere('assignee_id', $user->id);
                if ($membership->department_id) {
                    $people->orWhere('department_id', $membership->department_id);
                }
            }));
        });
    }

    public function canAccessBook(User $user, Scope $scope, Book $book): bool
    {
        if (! ScopeModuleService::entityEnabled($scope, $book) || $book->scope_id !== $scope->id || ! $this->allows($user, $scope, 'book.view')) {
            return false;
        }
        if ($scope->owner_id === $user->id) {
            return true;
        }
        if ($book->visibility === 'private' && $book->created_by !== $user->id) {
            return false;
        }
        $membership = $this->membership($user, $scope);
        if ($membership?->book_access_mode === 'none') {
            return false;
        }

        if ($membership?->project_access_mode === 'all' && in_array($book->visibility, ['scope', 'public'], true)) {
            return true;
        }

        return $membership?->book_access_mode === 'all'
            || ($book->project_id !== null && $this->canAccessProject($user, $scope, $book->project));
    }

    /** @param Builder<Book> $query */
    public function constrainBooks(Builder $query, User $user, Scope $scope): Builder
    {
        if (! $scope->moduleEnabled('booker')) {
            $query->where('kind', 'lightbook');
        }
        if (! $scope->moduleEnabled('content')) {
            $query->where(fn (Builder $books) => $books->whereNull('kind')->orWhere('kind', '!=', 'lightbook'));
        }
        if ($scope->owner_id === $user->id) {
            return $query;
        }
        $membership = $this->membership($user, $scope);
        if ($membership === null || $membership->book_access_mode === 'none') {
            return $query->whereRaw('1 = 0');
        }
        $query->where(fn (Builder $books): Builder => $books
            ->where('visibility', '!=', 'private')
            ->orWhere('created_by', $user->id));
        if ($membership->book_access_mode === 'projects') {
            if ($membership->project_access_mode === 'all') {
                $query->where(fn (Builder $books): Builder => $books
                    ->whereHas('project', fn (Builder $projects): Builder => $projects
                        ->where('visibility', '!=', 'private')
                        ->orWhere('created_by', $user->id))
                    ->orWhereIn('visibility', ['scope', 'public']));
            } elseif ($membership->project_access_mode === 'restricted') {
                $query->whereNotNull('project_id');
                $query->whereHas('project', fn (Builder $projects): Builder => $projects
                    ->where(fn (Builder $visible): Builder => $visible
                        ->where('visibility', '!=', 'private')
                        ->orWhere('created_by', $user->id))
                    ->whereHas('members', fn (Builder $members): Builder => $members->where('user_id', $user->id)->where('is_active', true)));
            } else {
                $query->whereRaw('1 = 0');
            }

            return $query;
        }

        return $query;
    }

    /** @param array<string, mixed>|null $permissions */
    private function isAllowed(?array $permissions, string $ability): bool
    {
        return in_array('*', $permissions['allow'] ?? [], true)
            || in_array($ability, $permissions['allow'] ?? [], true);
    }

    /** @param array<string, mixed>|null $permissions */
    private function isDenied(?array $permissions, string $ability): bool
    {
        return in_array('*', $permissions['deny'] ?? [], true)
            || in_array($ability, $permissions['deny'] ?? [], true);
    }
}
