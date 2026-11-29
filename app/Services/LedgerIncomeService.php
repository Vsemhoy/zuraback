<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\LedgerAccount;
use App\Models\LedgerIncomeType;
use App\Models\LedgerPayrollProfile;
use App\Models\LedgerTransaction;
use App\Models\LedgerTransitGroup;
use App\Models\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LedgerIncomeService
{
    public const MODELS = ['type' => LedgerIncomeType::class, 'transit' => LedgerTransitGroup::class, 'profile' => LedgerPayrollProfile::class];

    public function __construct(private readonly LedgerAccessService $access, private readonly ContractorContext $context, private readonly LedgerPayrollCalculator $calculator) {}

    public function query(Request $request, Scope $scope, string $kind, string $ability = 'ledger.view'): Builder
    {
        return self::MODELS[$kind]::where('scope_id', $scope->id)->whereIn('project_id', $this->access->projects($this->context->actor($request), $scope, $ability)->select('id'));
    }

    public function catalogs(Request $request, Scope $scope): array
    {
        $result = [];
        foreach (['type' => 'income_types', 'transit' => 'transit_groups', 'profile' => 'payroll_profiles'] as $kind => $key) {
            $result[$key] = $this->query($request, $scope, $kind)->orderBy('title')->get();
        }
        $ids = $this->access->accounts($this->context->actor($request), $scope)->select('id');
        $movements = LedgerTransaction::where('scope_id', $scope->id)->whereIn('account_id', $ids)->whereNotNull('transit_group_id')
            ->whereIn('status', ['posted', 'planned'])->selectRaw('transit_group_id, kind, status, occurred_on, SUM(amount_minor) AS amount_minor')
            ->groupBy('transit_group_id', 'kind', 'status', 'occurred_on')->get()->groupBy('transit_group_id');
        $result['transit_groups']->each(function ($group) use ($movements): void {
            $actual = $forecast = 0;
            foreach ($movements[$group->id] ?? [] as $row) {
                $amount = (int) $row->amount_minor * ($row->kind === 'income' ? 1 : -1);
                $forecast += $amount;
                if ($row->status === 'posted' && $row->occurred_on->toDateString() <= now()->toDateString()) {
                    $actual += $amount;
                }
            }
            $group->setAttribute('balance_today_minor', (string) $actual);
            $group->setAttribute('forecast_minor', (string) $forecast);
        });

        return $result;
    }

    public function save(Request $request, Scope $scope, string $kind, array $data, ?string $id = null): mixed
    {
        return DB::transaction(function () use ($request, $scope, $kind, $data, $id) {
            Scope::whereKey($scope->id)->lockForUpdate()->firstOrFail();
            $ability = $kind === 'transit' ? 'ledger.write' : 'ledger.manage';
            $record = $id ? $this->query($request, $scope, $kind)->lockForUpdate()->findOrFail($id) : new (self::MODELS[$kind]);
            $project = $id ? $record->project_id : $data['project_id'];
            abort_unless($this->access->projects($this->context->actor($request), $scope, $ability)->whereKey($project)->exists(), 403);
            if ($id) {
                abort_unless($record->revision === $data['revision'], 409, 'Обновите запись: версия уже изменилась.');
            }
            $before = $id ? $record->attributesToArray() : null;
            if (isset($data['version'])) {
                $version = $data['version'];
                $this->calculator->calculate($version, 'gross', '100000.00');
                $versions = $record->versions ?? [];
                if (count($versions) >= 100) {
                    throw ValidationException::withMessages(['version' => 'Достигнут предел 100 версий; создайте новый профиль.']);
                }
                if ($versions && $version['effective_from'] <= end($versions)['effective_from']) {
                    throw ValidationException::withMessages(['version.effective_from' => 'Новая версия должна начинаться позже предыдущей. Старые версии неизменны.']);
                }
                $versions[] = [...$version, 'number' => count($versions) + 1];
                $data['versions'] = $versions;
            }
            unset($data['revision'], $data['version']);
            $record->fill([...$data, 'scope_id' => $scope->id]);
            if ($id) {
                $record->revision++;
            }
            $record->save();
            ActivityLog::create(['scope_id' => $scope->id, 'actor_id' => $this->context->actor($request)->id,
                'subject_type' => 'ledger_income_'.$kind, 'subject_id' => $record->id, 'action' => 'ledger.income_setting_saved',
                'before' => $before, 'after' => $record->attributesToArray(), 'context' => $this->context->auditMetadata($request)]);

            return $record;
        });
    }

    public function preview(Request $request, Scope $scope, LedgerAccount $account, array $input, string $date, bool $allowArchived = false): array
    {
        $profile = $this->query($request, $scope, 'profile')->where('project_id', $account->project_id)->findOrFail($input['profile_id']);
        if ($profile->is_archived && ! $allowArchived) {
            throw ValidationException::withMessages(['payroll' => 'Профиль находится в архиве.']);
        }
        $version = null;
        foreach ($profile->versions as $candidate) {
            if ($candidate['effective_from'] <= $date) {
                $version = $candidate;
            }
        }
        if (! $version) {
            throw ValidationException::withMessages(['payroll' => 'На дату операции ещё нет действующей версии профиля.']);
        }

        return [...$this->calculator->calculate($version, $input['mode'], $input['amount']),
            'profile_id' => $profile->id, 'profile_title' => $profile->title, 'version' => $version,
            'occurred_on' => $date, 'currency' => $account->currency];
    }

    public function classify(Request $request, Scope $scope, LedgerAccount $account, array $data, ?LedgerTransaction $old): array
    {
        $kind = $old?->kind ?? $data['kind'];
        $income = array_key_exists('income_type_id', $data) ? $data['income_type_id'] : $old?->income_type_id;
        $transit = array_key_exists('transit_group_id', $data) ? $data['transit_group_id'] : $old?->transit_group_id;
        $snapshot = $old?->payroll_snapshot;
        if (array_key_exists('payroll', $data) && $data['payroll'] === null) {
            $snapshot = null;
        }
        if ($income && ($kind !== 'income' || $transit)) {
            throw ValidationException::withMessages(['income_type_id' => 'Тип дохода доступен только для собственного дохода.']);
        }
        if ($transit && (! in_array($kind, ['income', 'expense'], true) || $old?->exploitation_entry_id)) {
            throw ValidationException::withMessages(['transit_group_id' => 'Транзит — отдельный приход или расход, без привязки к эксплуатации.']);
        }
        foreach (['type' => $income, 'transit' => $transit] as $type => $id) {
            if (! $id) {
                continue;
            }
            $record = $this->query($request, $scope, $type)->where('project_id', $account->project_id)->findOrFail($id);
            $previous = $type === 'type' ? $old?->income_type_id : $old?->transit_group_id;
            if (($record->is_archived && $id !== $previous) || ($type === 'transit' && $record->currency !== $account->currency)) {
                throw ValidationException::withMessages([$type === 'type' ? 'income_type_id' : 'transit_group_id' => 'Выберите активную запись проекта в валюте счёта.']);
            }
        }
        if (isset($data['payroll']) || $snapshot) {
            if ($kind !== 'income' || $transit) {
                throw ValidationException::withMessages(['payroll' => 'Расчёт удержаний доступен только для собственного дохода.']);
            }
            $date = $data['occurred_on'] ?? $old?->occurred_on->toDateString();
            if (isset($data['payroll'])) {
                $snapshot = $this->preview($request, $scope, $account, $data['payroll'], $date, ($old?->payroll_snapshot['profile_id'] ?? null) === $data['payroll']['profile_id']);
                if (isset($data['payroll']['version_number'])) {
                    abort_unless($snapshot['version']['number'] === (int) $data['payroll']['version_number'], 409, 'Ставки изменились после предпросмотра. Рассчитайте операцию ещё раз.');
                }
            } elseif ($date !== $snapshot['occurred_on']) {
                throw ValidationException::withMessages(['payroll' => 'Дата изменилась. Пересчитайте профиль явно или отсоедините расчёт.']);
            }
            $actual = isset($data['amount_minor']) ? $data['amount_minor'] : $old?->amount_minor;
            if ((string) $actual !== $snapshot['net_minor']) {
                throw ValidationException::withMessages(['amount' => 'Сумма операции должна совпадать с суммой на руки. Пересчитайте профиль либо отсоедините расчёт.']);
            }
        }
        unset($data['payroll']);

        return [...$data, 'income_type_id' => $income, 'transit_group_id' => $transit, 'payroll_snapshot' => $snapshot];
    }
}
