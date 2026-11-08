<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class SpecificationCompositionRequest extends WorkspaceRequest
{
    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1'], ...self::blockRules('composition', true)];
    }

    public static function blockRules(string $field, bool $document = false): array
    {
        $group = $document ? 'master' : 'subpoints';
        $types = ['markdown', 'callout', 'code', 'divider', 'link', 'image', 'svg', $group];

        return [
            $field => [$document ? 'present' : 'sometimes', 'array', 'list', 'max:100'],
            "$field.*" => ['array:id,type,title,text,url,language,item_ids'],
            "$field.*.id" => ['required', 'ulid', 'distinct:ignore_case'],
            "$field.*.type" => ['required', Rule::in($types)],
            "$field.*.title" => ['nullable', 'string', 'max:255'],
            "$field.*.text" => ['nullable', 'string', 'max:50000'],
            "$field.*.url" => ['nullable', 'url:http,https', 'max:2048', "required_if:$field.*.type,link,image"],
            "$field.*.language" => ['nullable', 'string', 'max:40'],
            "$field.*.item_ids" => ['array', 'list', "present_if:$field.*.type,$group", "prohibited_unless:$field.*.type,$group"],
            "$field.*.item_ids.*" => ['required', 'ulid', 'distinct:ignore_case'],
        ];
    }
}
