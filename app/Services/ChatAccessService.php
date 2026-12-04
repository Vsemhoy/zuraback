<?php

namespace App\Services;

use App\Models\ChatGroup;
use App\Models\ChatTopic;
use App\Models\Project;
use App\Models\Scope;
use App\Models\User;

class ChatAccessService
{
    public function __construct(private readonly ContractorAccessService $access) {}

    public function member(User $user, Scope $scope): bool
    {
        return $user->isReal() && $user->is_active && $user->status === 'active' && $scope->is_active
            && $scope->moduleEnabled('chat')
            && ($scope->owner_id === $user->id || $this->access->membership($user, $scope) !== null);
    }

    public function project(User $user, Scope $scope, Project $project): bool
    {
        foreach (array_unique(array_column(ChatToolRegistry::SOURCES, 'ability')) as $ability) {
            if ($this->access->canAccessProject($user, $scope, $project, $ability)) {
                return true;
            }
        }

        return false;
    }

    public function group(User $user, Scope $scope, ChatGroup $group): bool
    {
        return $group->scope_id === $scope->id && $group->user_id === $user->id && $this->member($user, $scope)
            && ($group->project_id === null || ($group->project !== null && $this->project($user, $scope, $group->project)));
    }

    public function topic(User $user, Scope $scope, ChatTopic $topic): bool
    {
        return $topic->group !== null && $this->group($user, $scope, $topic->group);
    }
}
