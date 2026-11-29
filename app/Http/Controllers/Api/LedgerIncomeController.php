<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveLedgerIncomeSettingRequest;
use App\Models\Scope;
use App\Services\ContractorContext;
use App\Services\LedgerAccessService;
use App\Services\LedgerIncomeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LedgerIncomeController extends Controller
{
    public function save(SaveLedgerIncomeSettingRequest $request, Scope $scope, LedgerIncomeService $service): JsonResponse
    {
        $id = $request->route('setting');

        return response()->json(['data' => $service->save($request, $scope, $request->route('settingKind'), $request->validated(), $id)], $id ? 200 : 201);
    }

    public function preview(Request $request, Scope $scope, LedgerIncomeService $service, LedgerAccessService $access, ContractorContext $context): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'ulid'], 'profile_id' => ['required', 'ulid'],
            'occurred_on' => ['required', 'date_format:Y-m-d'],
            'mode' => ['required', Rule::in(['net', 'gross', 'budget'])],
            'amount' => ['required', 'regex:/^[0-9]{1,10}(\\.[0-9]{1,2})?$/D'],
        ]);
        $account = $access->accounts($context->actor($request), $scope)->findOrFail($data['account_id']);

        return response()->json(['data' => $service->preview($request, $scope, $account, $data, $data['occurred_on'], true)]);
    }
}
