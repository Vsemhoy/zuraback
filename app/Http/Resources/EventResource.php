<?php

namespace App\Http\Resources;

use App\Services\ContractorAccessService;
use App\Services\ContractorContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $scope = $request->route('scope');
        $actor = app(ContractorContext::class)->actor($request);
        // Calendar pages may contain hundreds of occurrences for the same actor and scope.
        if (! $request->attributes->has('event_update_allowed')) {
            $request->attributes->set('event_update_allowed', app(ContractorAccessService::class)->allows($actor, $scope, 'task.update'));
        }
        $canUpdate = $request->attributes->get('event_update_allowed');
        $canManage = $canUpdate && $this->resource->isAuthorOrOwner($actor, $scope);

        return [
            ...parent::toArray($request),
            'comments_allowed' => $this->comments_enabled ?? $this->project?->event_comments_enabled ?? true,
            'can_edit' => $canUpdate && (! $this->is_locked || $canManage),
            'can_manage' => $canManage,
        ];
    }
}
