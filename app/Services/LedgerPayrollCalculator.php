<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class LedgerPayrollCalculator
{
    public const MAX = 999999999999;

    public function calculate(array $version, string $mode, string $amount): array
    {
        $input = LedgerMoney::parse($amount);
        $rules = $version['rules'];
        $deductionRate = array_sum(array_column(array_filter($rules, fn ($r) => $r['side'] === 'deduction'), 'rate_bps'));
        $employerRate = array_sum(array_column(array_filter($rules, fn ($r) => $r['side'] === 'employer'), 'rate_bps'));
        if ($input <= 0 || $deductionRate >= 10000 || $employerRate > 100000) {
            throw ValidationException::withMessages(['payroll' => 'Проверьте сумму и ставки: удержания меньше 100%, начисления сверху не больше 1000%.']);
        }
        $totals = fn (int $gross): array => [
            'gross' => $gross,
            'net' => $gross - intdiv($gross * $deductionRate + 5000, 10000),
            'budget' => $gross + intdiv($gross * $employerRate + 5000, 10000),
        ];
        $gross = $input;
        if ($mode !== 'gross') {
            $low = 0;
            $high = self::MAX;
            while ($low < $high) {
                $mid = intdiv($low + $high, 2);
                if ($totals($mid)[$mode] < $input) {
                    $low = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
            $gross = $low;
            if ($mode === 'budget' && $totals($gross)['budget'] > $input) {
                $gross--;
            }
            if ($mode === 'net' && $totals($gross)['net'] !== $input) {
                throw ValidationException::withMessages(['payroll' => 'Начисление превышает допустимый диапазон.']);
            }
        }
        $values = $totals($gross);
        if ($values['net'] <= 0 || $values['budget'] > self::MAX) {
            throw ValidationException::withMessages(['payroll' => 'Результат выходит за допустимый диапазон сумм.']);
        }
        // Largest remainder allocation keeps line totals equal to the rounded aggregate.
        $lines = [];
        foreach (['deduction', 'employer'] as $side) {
            $items = [];
            foreach ($rules as $i => $rule) {
                if ($rule['side'] === $side) {
                    $items[$i] = [...$rule, 'minor' => intdiv($gross * $rule['rate_bps'], 10000), 'remainder' => ($gross * $rule['rate_bps']) % 10000];
                }
            }
            $total = $side === 'deduction' ? $gross - $values['net'] : $values['budget'] - $gross;
            $remaining = $total - array_sum(array_column($items, 'minor'));
            uasort($items, fn ($a, $b) => $b['remainder'] <=> $a['remainder']);
            foreach ($items as &$item) {
                if ($remaining > 0) {
                    $item['minor']++;
                    $remaining--;
                }
                $item['amount_minor'] = (string) $item['minor'];
                unset($item['minor'], $item['remainder']);
            }
            unset($item);
            ksort($items);
            array_push($lines, ...array_values($items));
        }

        return [
            'mode' => $mode, 'input_amount' => LedgerMoney::decimal($input),
            'gross_minor' => (string) $gross, 'net_minor' => (string) $values['net'],
            'budget_minor' => (string) $values['budget'],
            'deductions_minor' => (string) ($gross - $values['net']),
            'employer_minor' => (string) ($values['budget'] - $gross),
            'unallocated_minor' => (string) ($mode === 'budget' ? $input - $values['budget'] : 0),
            'lines' => $lines, 'estimated' => true, 'method' => 'percentage-v1',
        ];
    }
}
