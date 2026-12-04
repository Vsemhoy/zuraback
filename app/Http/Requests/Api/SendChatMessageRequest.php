<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class SendChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isReal() === true;
    }

    public function rules(): array
    {
        return ['content' => ['required', 'string', 'max:4000'], 'client_id' => ['required', 'uuid']];
    }
}
