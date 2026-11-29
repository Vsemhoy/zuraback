<?php

namespace App\Http\Requests\Api;

use App\Services\LedgerMoney;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveLedgerIncomeSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $patch = $this->isMethod('PATCH');
        $kind = $this->route('settingKind');

        return [
            'title' => [$patch ? 'sometimes' : 'required', 'string', 'max:160'],
            'project_id' => [$patch ? 'prohibited' : 'required', 'ulid'],
            'revision' => [$patch ? 'required' : 'prohibited', 'integer', 'min:1'],
            'is_archived' => ['sometimes', 'boolean'],
            'currency' => [$kind === 'transit' && ! $patch ? 'required' : 'prohibited', Rule::in(LedgerMoney::CURRENCIES)],
            'counterparty' => [$kind === 'transit' ? 'nullable' : 'prohibited', 'string', 'max:255'],
            'version' => [$kind === 'profile' ? ($patch ? 'sometimes' : 'required') : 'prohibited', 'array:effective_from,rules'],
            'version.effective_from' => ['required_with:version', 'date_format:Y-m-d'],
            'version.rules' => ['required_with:version', 'array', 'min:1', 'max:20'],
            'version.rules.*' => ['array:label,side,rate_bps'],
            'version.rules.*.label' => ['required', 'string', 'max:120'],
            'version.rules.*.side' => ['required', Rule::in(['deduction', 'employer'])],
            'version.rules.*.rate_bps' => ['required', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
