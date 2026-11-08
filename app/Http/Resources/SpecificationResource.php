<?php

namespace App\Http\Resources;

use App\Services\SpecificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SpecificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($request->route()?->getActionMethod() === 'index') {
            return [...$this->resource->only(['id', 'scope_id', 'project_id', 'title', 'description', 'visibility', 'status', 'revision', 'updated_at', 'items_count', 'requirements_count', 'accepted_count']),
                'code' => 'SPC-'.$this->number, 'project' => $this->project?->only(['id', 'title', 'key', 'color']), 'creator' => $this->creator?->only(['id', 'name'])];
        }

        return app(SpecificationService::class)->present($request, $request->route('scope'), $this->resource);
    }
}
