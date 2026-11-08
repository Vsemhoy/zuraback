<?php

namespace App\Http\Requests\Api;

class SpecificationActionRequest extends WorkspaceRequest
{
    public function rules(): array
    {
        return [
            'revision' => [$this->isMethod('GET') ? 'sometimes' : 'required', 'integer', 'min:1'],
            'items' => ['sometimes', 'array', 'max:2000'],
            'items.*' => ['required', 'array:id,parent_id,sort_order'],
            'items.*.id' => ['required', 'ulid', 'distinct'],
            'items.*.parent_id' => ['present', 'nullable', 'ulid'],
            'items.*.sort_order' => ['required', 'integer', 'min:0', 'max:1000000'],
            'task_id' => ['sometimes', 'ulid'],
            'content' => ['sometimes', 'required', 'string', 'max:20000'],
            'parent_id' => ['sometimes', 'nullable', 'ulid'],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
