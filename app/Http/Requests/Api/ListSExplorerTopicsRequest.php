<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class ListSExplorerTopicsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'category' => ['sometimes', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'source' => ['sometimes', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'status' => ['sometimes', 'in:ready,pending,retry,auth_required,needs_review,expired,outside_window'],
            'after' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
