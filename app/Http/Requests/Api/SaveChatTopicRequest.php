<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class SaveChatTopicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isReal() === true;
    }

    public function rules(): array
    {
        return ['title' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:160'],
            'is_archived' => ['sometimes', 'boolean'], 'chat_group_id' => ['sometimes', 'ulid']];
    }
}
