<?php

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\Project;
use App\Models\Scope;
use App\Models\User;
use App\Services\LedgerPayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LedgerIncomeTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $this->travelTo(now()->setDate(2026, 11, 30)->startOfDay());
        $owner = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $owner->id]);
        $project = Project::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id]);
        $account = LedgerAccount::factory()->create(['project_id' => $project->id, 'opening_minor' => '0']);
        $this->actingAs($owner)->withHeaders(['X-App-Request' => 'Zuratax', 'Accept' => 'application/json']);

        return [$scope, $project, $account, $owner, "/api/scopes/{$scope->id}/ledger"];
    }

    private function version(string $date = '2026-01-01', int $rate = 1300): array
    {
        return ['effective_from' => $date, 'rules' => [
            ['label' => 'Налог', 'side' => 'deduction', 'rate_bps' => $rate],
            ['label' => 'Взносы', 'side' => 'employer', 'rate_bps' => 3000],
        ]];
    }

    private function profile(string $url, Project $project): array
    {
        return $this->postJson("$url/payroll-profiles", ['project_id' => $project->id, 'title' => 'Зарплата', 'version' => $this->version()])->assertCreated()->json('data');
    }

    private function transaction(LedgerAccount $account, array $extra = []): array
    {
        return [...['account_id' => $account->id, 'kind' => 'income', 'amount' => '87000.00', 'title' => 'Выплата', 'occurred_on' => '2026-11-15', 'status' => 'posted', 'idempotency_key' => (string) Str::uuid()], ...$extra];
    }

    public function test_three_calculation_directions_use_gross_as_the_base_and_never_create_synthetic_payments(): void
    {
        [, $project,$account,,$url] = $this->workspace();
        $profile = $this->profile($url, $project);
        foreach (['net' => '87000.00', 'gross' => '100000.00', 'budget' => '130000.00'] as $mode => $amount) {
            $this->postJson("$url/payroll-preview", ['account_id' => $account->id, 'profile_id' => $profile['id'], 'occurred_on' => '2026-11-15', 'mode' => $mode, 'amount' => $amount])
                ->assertOk()->assertJsonPath('data.net_minor', '8700000')->assertJsonPath('data.gross_minor', '10000000')
                ->assertJsonPath('data.budget_minor', '13000000')->assertJsonPath('data.deductions_minor', '1300000')->assertJsonPath('data.employer_minor', '3000000');
        }
        $this->postJson("$url/payroll-preview", ['account_id' => $account->id, 'profile_id' => $profile['id'], 'occurred_on' => '2026-11-15', 'mode' => 'budget', 'amount' => '100000'])
            ->assertOk()->assertJsonPath('data.net_minor', '6692308')->assertJsonPath('data.gross_minor', '7692308');
        $this->assertDatabaseCount('ledger_transactions', 0);
        $payload = $this->transaction($account, ['payroll' => ['profile_id' => $profile['id'], 'mode' => 'gross', 'amount' => '100000']]);
        $id = $this->postJson("$url/transactions", $payload)->assertCreated()->assertJsonPath('data.payroll_snapshot.version.number', 1)->json('data.id');
        $this->postJson("$url/transactions", $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->getJson("$url/options")->assertJsonPath('data.accounts.0.balance_minor', '8700000');
        $this->assertDatabaseHas('activity_logs', ['subject_id' => $id, 'action' => 'ledger.transaction_created']);
    }

    public function test_profile_history_does_not_rewrite_saved_calculations_and_date_changes_require_explicit_recalculation(): void
    {
        [, $project,$account,,$url] = $this->workspace();
        $profile = $this->profile($url, $project);
        $id = $this->postJson("$url/transactions", $this->transaction($account, ['payroll' => ['profile_id' => $profile['id'], 'mode' => 'gross', 'amount' => '100000']]))->assertCreated()->json('data.id');
        $this->patchJson("$url/payroll-profiles/{$profile['id']}", ['revision' => 1, 'version' => $this->version('2026-11-01', 1500)])->assertOk()->assertJsonCount(2, 'data.versions');
        $this->patchJson("$url/transactions/$id", ['revision' => 1, 'payroll' => ['profile_id' => $profile['id'], 'mode' => 'net', 'amount' => '87000', 'version_number' => 1]])->assertConflict();
        $this->patchJson("$url/transactions/$id", ['revision' => 1, 'title' => 'Уточнено'])->assertOk()->assertJsonPath('data.payroll_snapshot.version.number', 1)->assertJsonPath('data.payroll_snapshot.net_minor', '8700000');
        $this->patchJson("$url/transactions/$id", ['revision' => 2, 'occurred_on' => '2026-11-16'])->assertUnprocessable()->assertJsonValidationErrors('payroll');
        $this->patchJson("$url/transactions/$id", ['revision' => 2, 'amount' => '100'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->patchJson("$url/transactions/$id", ['revision' => 2, 'occurred_on' => '2026-11-16', 'amount' => '85000', 'payroll' => ['profile_id' => $profile['id'], 'mode' => 'gross', 'amount' => '100000']])
            ->assertOk()->assertJsonPath('data.payroll_snapshot.version.number', 2);
        $this->patchJson("$url/payroll-profiles/{$profile['id']}", ['revision' => 1, 'title' => 'Stale'])->assertConflict();
        $this->patchJson("$url/payroll-profiles/{$profile['id']}", ['revision' => 2, 'version' => $this->version('2026-10-01')])->assertUnprocessable();
        $this->patchJson("$url/transactions/$id", ['revision' => 3, 'payroll' => null, 'amount' => '100'])->assertOk()->assertJsonPath('data.payroll_snapshot', null);
    }

    public function test_transit_changes_cash_and_forecast_but_not_own_reports_and_groups_support_partial_settlement(): void
    {
        [, $project,$account,,$url] = $this->workspace();
        $group = $this->postJson("$url/transit-groups", ['project_id' => $project->id, 'title' => 'Оплата за друга', 'currency' => 'RUB'])->assertCreated()->json('data.id');
        $this->postJson("$url/transactions", $this->transaction($account, ['amount' => '1000', 'transit_group_id' => $group]))->assertCreated();
        $expense = $this->postJson("$url/transactions", $this->transaction($account, ['kind' => 'expense', 'amount' => '600', 'transit_group_id' => $group]))->assertCreated()->json('data.id');
        $this->postJson("$url/transactions", $this->transaction($account, ['kind' => 'expense', 'amount' => '200', 'transit_group_id' => $group, 'status' => 'planned', 'occurred_on' => '2026-12-01']))->assertCreated();
        $this->getJson("$url/options")->assertOk()->assertJsonPath('data.accounts.0.balance_minor', '40000')->assertJsonPath('data.transit_groups.0.balance_today_minor', '40000')->assertJsonPath('data.transit_groups.0.forecast_minor', '20000');
        $this->getJson("$url/report?start=2026-11&end=2026-11")->assertOk()->assertJsonPath('data.months.0.income', '0')->assertJsonPath('data.months.0.expense', '0')->assertJsonPath('data.months.0.closing_minor', '40000')->assertJsonPath('data.months.0.transit_income', '100000');
        $this->getJson("$url/report?start=2026-11&end=2026-12&forecast=1&group_by=categories")->assertOk()->assertJsonCount(0, 'data.categories');
        $this->getJson("$url/report?start=2026-11&end=2026-12&forecast=1&group_by=income")->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson("$url/transactions?economic_role=own")->assertJsonCount(0, 'data');
        $this->getJson("$url/transactions?transit_group_id=$group")->assertJsonCount(3, 'data')->assertJsonPath('meta.totals.0.expense', '0')->assertJsonPath('meta.totals.0.transit_expense', '60000');
        $this->deleteJson("$url/transactions/$expense", ['revision' => 1])->assertOk();
        $this->getJson("$url/options")->assertJsonPath('data.transit_groups.0.balance_today_minor', '100000');
        $this->postJson("$url/transactions/$expense/restore", ['revision' => 2])->assertOk();
        $this->getJson("$url/options")->assertJsonPath('data.transit_groups.0.balance_today_minor', '40000');
    }

    public function test_income_classes_report_salary_separately_and_only_calculated_payments_have_gross_estimates(): void
    {
        [, $project,$account,,$url] = $this->workspace();
        $type = $this->postJson("$url/income-types", ['project_id' => $project->id, 'title' => 'Зарплата'])->assertCreated()->json('data.id');
        $profile = $this->profile($url, $project);
        $this->postJson("$url/transactions", $this->transaction($account, ['income_type_id' => $type, 'payroll' => ['profile_id' => $profile['id'], 'mode' => 'net', 'amount' => '87000']]))->assertCreated();
        $this->postJson("$url/transactions", $this->transaction($account, ['amount' => '100']))->assertCreated();
        $rows = collect($this->getJson("$url/report?start=2026-11&end=2026-11&group_by=income")->assertOk()->json('data.items'))->keyBy('title');
        $this->assertSame('8700000', $rows['Зарплата']['net_minor']);
        $this->assertSame('13000000', $rows['Зарплата']['budget_minor']);
        $this->assertSame('10000', $rows['Без типа дохода']['net_minor']);
        $this->assertSame('0', $rows['Без типа дохода']['gross_minor']);
        $this->getJson("$url/transactions?income_type_id=$type")->assertJsonCount(1, 'data');
        $this->patchJson("$url/income-types/$type", ['revision' => 1, 'is_archived' => true])->assertOk();
        $this->postJson("$url/transactions", $this->transaction($account, ['income_type_id' => $type]))->assertUnprocessable();
    }

    public function test_cross_project_and_currency_references_and_invalid_classifications_are_rejected(): void
    {
        [$scope,$project,$account,,$url] = $this->workspace();
        $other = Project::factory()->create(['scope_id' => $scope->id]);
        $type = $this->postJson("$url/income-types", ['project_id' => $other->id, 'title' => 'Другой'])->assertCreated()->json('data.id');
        $this->postJson("$url/transactions", $this->transaction($account, ['income_type_id' => $type]))->assertNotFound();
        $group = $this->postJson("$url/transit-groups", ['project_id' => $project->id, 'title' => 'USD', 'currency' => 'USD'])->assertCreated()->json('data.id');
        $this->postJson("$url/transactions", $this->transaction($account, ['transit_group_id' => $group]))->assertUnprocessable();
        $this->postJson("$url/transactions", $this->transaction($account, ['kind' => 'expense', 'income_type_id' => $type]))->assertUnprocessable();
        $this->postJson("$url/transactions", $this->transaction($account, ['payroll_snapshot' => ['net_minor' => '1']]))->assertUnprocessable();
        $this->postJson("$url/payroll-profiles", ['project_id' => $project->id, 'title' => 'Неверно', 'version' => $this->version('2026-01-01', 10000)])->assertUnprocessable();
        $profile = $this->profile($url, $project);
        $this->postJson("$url/payroll-preview", ['account_id' => $account->id, 'profile_id' => $profile['id'], 'occurred_on' => '2025-12-31', 'mode' => 'net', 'amount' => '1'])->assertUnprocessable();
        $this->assertDatabaseCount('ledger_transactions', 0);
    }

    public function test_catalogs_and_previews_follow_project_access_and_agent_capabilities(): void
    {
        [$scope,$project,$account,,$url] = $this->workspace();
        $profile = $this->profile($url, $project);
        $member = User::factory()->create();
        $scope->members()->create(['user_id' => $member->id, 'role' => 'member', 'project_access_mode' => 'restricted', 'permissions' => ['allow' => ['ledger.view', 'ledger.write']]]);
        $this->actingAs($member);
        $this->getJson("$url/options")->assertJsonCount(0, 'data.payroll_profiles');
        $this->postJson("$url/payroll-preview", ['account_id' => $account->id, 'profile_id' => $profile['id'], 'occurred_on' => '2026-11-15', 'mode' => 'net', 'amount' => '100'])->assertNotFound();
        $project->members()->create(['user_id' => $member->id, 'is_active' => true]);
        $this->postJson("$url/income-types", ['project_id' => $project->id, 'title' => 'Запрещено'])->assertForbidden();
        $this->postJson("$url/transit-groups", ['project_id' => $project->id, 'title' => 'Разрешено', 'currency' => 'RUB'])->assertCreated();
        $agent = User::factory()->create(['type' => 'agent']);
        $scope->members()->create(['user_id' => $agent->id, 'role' => 'admin', 'project_access_mode' => 'all']);
        Sanctum::actingAs($agent, ['ledger.view']);
        $this->postJson("/api/agent/scopes/{$scope->id}/ledger/payroll-profiles", ['project_id' => $project->id, 'title' => 'Запрещено', 'version' => $this->version()])->assertForbidden();
        $this->postJson("/api/agent/scopes/{$scope->id}/ledger/transit-groups", ['project_id' => $project->id, 'title' => 'Запрещено', 'currency' => 'RUB'])->assertForbidden();
    }

    public function test_rounding_reconciles_lines_and_budget_remainders_without_floats(): void
    {
        $calculator = app(LedgerPayrollCalculator::class);
        $result = $calculator->calculate($this->version(), 'budget', '100000.01');
        $this->assertSame('7692308', $result['gross_minor']);
        $this->assertSame('10000000', $result['budget_minor']);
        $this->assertSame('1', $result['unallocated_minor']);
        $split = ['rules' => [
            ['label' => 'A', 'side' => 'deduction', 'rate_bps' => 1300],
            ['label' => 'B', 'side' => 'deduction', 'rate_bps' => 1300],
            ['label' => 'C', 'side' => 'employer', 'rate_bps' => 3000],
        ]];
        $result = $calculator->calculate($split, 'gross', '0.03');
        $this->assertSame('2', $result['net_minor']);
        $this->assertSame('1', $result['deductions_minor']);
        $this->assertSame('1', $result['lines'][0]['amount_minor']);
        $this->assertSame('0', $result['lines'][1]['amount_minor']);
        $this->assertSame('4', $result['budget_minor']);
    }

    public function test_copy_keeps_transit_classification_and_payroll_moves_require_the_editor(): void
    {
        [, $project,$account,,$url] = $this->workspace();
        $group = $this->postJson("$url/transit-groups", ['project_id' => $project->id, 'title' => 'Группа', 'currency' => 'RUB'])->assertCreated()->json('data.id');
        $id = $this->postJson("$url/transactions", $this->transaction($account, ['transit_group_id' => $group]))->assertCreated()->json('data.id');
        $this->postJson("$url/transactions/$id/move", ['revision' => 1, 'side' => 'source', 'account_id' => $account->id, 'occurred_on' => '2026-11-16', 'copy' => true, 'idempotency_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.transit_group_id', $group);
        $profile = $this->profile($url, $project);
        $pay = $this->postJson("$url/transactions", $this->transaction($account, ['payroll' => ['profile_id' => $profile['id'], 'mode' => 'net', 'amount' => '87000']]))->assertCreated()->json('data.id');
        $this->postJson("$url/transactions/$pay/move", ['revision' => 1, 'side' => 'source', 'account_id' => $account->id, 'occurred_on' => '2026-11-16'])->assertUnprocessable();
    }
}
