<?php

namespace App\Http\Requests\Api;

use App\Models\SpecificationItem;
use App\Services\ContractorContext;

class SpecificationTaskRequest extends StoreTaskRequest
{
    protected function prepareForValidation(): void
    {
        $specification = $this->route('specification');
        $item = $this->route('item');
        if (! $item instanceof SpecificationItem || $item->specification_id !== $specification?->id) {
            abort(404);
        }
        $item->loadMissing('responsible');
        $responsible = $item->responsible;
        $actor = app(ContractorContext::class)->actor($this);
        $this->mergeIfMissing([
            'title' => $item->title,
            'description' => 'Источник: [пункт спецификации](/specifications/'.$specification->scope_id.'/'.$specification->id.'?item='.$item->id.')',
            'project_id' => $specification->project_id,
            'assignee_id' => $responsible?->type === 'agent' ? ($actor->is_executor ? $actor->id : null) : $responsible?->id,
            'is_agent_delegatable' => $responsible?->type === 'agent',
            'delegated_agent_id' => $responsible?->type === 'agent' ? $responsible->id : null,
        ]);
    }

    public function rules(): array
    {
        return [...parent::rules(), 'revision' => ['required', 'integer', 'min:1'], 'idempotency_key' => ['required', 'uuid'], 'parent_id' => ['prohibited']];
    }
}
