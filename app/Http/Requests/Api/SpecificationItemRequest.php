<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class SpecificationItemRequest extends WorkspaceRequest
{
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'title' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:255'],
            'kind' => ['sometimes', Rule::in(['section', 'requirement', 'note'])],
            'content' => ['sometimes', 'nullable', 'string', 'max:100000'],
            ...SpecificationCompositionRequest::blockRules('blocks'),
            'master_id' => [$this->isMethod('POST') ? 'sometimes' : 'prohibited', 'ulid'],
            'subpoints_group_id' => [$this->isMethod('POST') ? 'sometimes' : 'prohibited', 'ulid', 'prohibits:master_id'],
            'parent_id' => ['required_with:subpoints_group_id', 'nullable', 'ulid'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'responsible_id' => ['sometimes', 'nullable', 'ulid'],
            'acceptance_criteria' => ['sometimes', 'array', 'max:100'],
            'acceptance_criteria.*' => ['required', 'string', 'max:1000'],
            'agreement_status' => ['sometimes', Rule::in(['draft', 'agreed'])],
            'implementation_status' => ['sometimes', Rule::in(['todo', 'in_progress', 'blocked', 'implemented'])],
            'acceptance_status' => ['sometimes', Rule::in(['unchecked', 'review', 'accepted', 'changes_requested'])],
            'acceptance_note' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }
}
