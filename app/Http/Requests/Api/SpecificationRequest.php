<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class SpecificationRequest extends WorkspaceRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'project_id' => ['sometimes', 'nullable', 'ulid', Rule::exists('projects', 'id')->where('scope_id', $this->route('scope')->id)],
            'visibility' => ['sometimes', Rule::in(['private', 'scope'])],
            'revision' => [$creating ? 'sometimes' : 'required', 'integer', 'min:1'],
        ];
    }
}
