<?php

namespace App\Http\Requests\Api;

use App\Services\ChatHttpPolicy;
use App\Services\ChatToolRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveChatGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isReal() === true;
    }

    public function rules(): array
    {
        return [
            'title' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:160'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'project_id' => ['nullable', 'ulid'],
            'sources' => ['nullable', 'array', 'min:1', 'max:30'],
            'sources.*' => ['string', 'distinct', Rule::in(array_keys(ChatToolRegistry::SOURCES))],
            'revision' => [$this->isMethod('PATCH') ? 'required' : 'sometimes', 'integer', 'min:1'],
            'http_rules' => ['nullable', 'array', 'max:10'],
            'web_enabled' => ['sometimes', 'boolean'],
            'bo_enabled' => ['sometimes', 'boolean'],
            'http_rules.*' => ['array:url,methods'],
            'http_rules.*.url' => ['required', 'string', 'max:2048', function ($attribute, $value, $fail) {
                try {
                    app(ChatHttpPolicy::class)->parse($value);
                    if (str_contains($value, '?')) {
                        $fail('В разрешённом адресе укажите только сервер и путь, без query-параметров.');
                    }
                } catch (\RuntimeException $e) {
                    $fail($e->getMessage());
                }
            }],
            'http_rules.*.methods' => ['required', 'array', 'min:1', 'max:3'],
            'http_rules.*.methods.*' => ['required', 'string', Rule::in(['GET', 'HEAD', 'POST'])],
        ];
    }
}
