<?php

namespace OpenHisab;

use OpenHisab\Support\Db;
use OpenHisab\Support\Money;
use OpenHisab\Support\Sql;

/**
 * Runs the portable report queries in spec/reports and shapes their rows. Amounts leave as decimal strings
 * with two places, signed debit-positive.
 */
final class ReportEngine
{
    public function __construct(private Db $db, private Sql $sql) {}

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    public function run(string $name, array $params): array
    {
        [$query, $bindings] = Sql::bind($this->sql->report($name), $params);

        return array_map(fn (object $r) => (array) $r, $this->db->select($query, $bindings));
    }

    /** @return list<array<string, string>> */
    public function trialBalance(int $companyId, string $from, string $to, bool $includeClosing, bool $excludePairs): array
    {
        $rows = $this->run('trial_balance', [
            'company' => $companyId, 'from' => $from, 'to' => $to, 'fy_start' => $this->yearStart($companyId, $from),
            'include_closing' => (int) $includeClosing, 'exclude_pairs' => (int) $excludePairs,
        ]);

        return array_map(fn (array $r) => [
            'code' => $r['code'], 'name' => $r['name'], 'class' => $r['class'],
            'opening' => Money::out($r['opening']), 'period_dr' => Money::out($r['period_dr']),
            'period_cr' => Money::out($r['period_cr']), 'closing' => Money::out($r['closing']),
        ], $rows);
    }

    /** @return array{opening: string, lines: list<array<string, mixed>>, closing: string} */
    public function ledger(int $companyId, string $account, string $from, string $to): array
    {
        $params = ['company' => $companyId, 'account' => $account, 'from' => $from, 'to' => $to,
            'fy_start' => $this->yearStart($companyId, $from), 'include_closing' => 0];

        $balance = Money::of($this->run('ledger_opening', $params)[0]['balance'] ?? '0');
        $opening = $balance;
        $lines = [];
        foreach ($this->run('ledger_lines', $params) as $line) {
            $balance = $balance->plus(Money::of($line['debit']))->minus(Money::of($line['credit']));
            $lines[] = array_merge($line, ['debit' => Money::out($line['debit']), 'credit' => Money::out($line['credit']), 'balance' => Money::out($balance)]);
        }

        return ['opening' => Money::out($opening), 'lines' => $lines, 'closing' => Money::out($balance)];
    }

    /** @return list<array<string, mixed>> */
    public function dayBook(int $companyId, string $from, string $to, bool $excludePairs): array
    {
        return array_map(fn (array $r) => array_merge($r, ['debit' => Money::out($r['debit']), 'credit' => Money::out($r['credit'])]),
            $this->run('day_book', ['company' => $companyId, 'from' => $from, 'to' => $to,
                'include_closing' => 0, 'exclude_pairs' => (int) $excludePairs]));
    }

    /** @return array<string, mixed> */
    public function receiptsAndPayments(int $companyId, string $from, string $to): array
    {
        $params = ['company' => $companyId, 'from' => $from, 'to' => $to];
        $receipts = $payments = [];
        $totalIn = $totalOut = Money::of('0');
        foreach ($this->run('cash_analysis', $params) as $r) {
            $effect = Money::of($r['cash_effect']);
            if ($effect->isZero()) {
                continue;
            }
            $row = ['code' => $r['code'], 'name' => $r['name'], 'fund' => $r['fund'], 'amount' => Money::out($effect->abs())];
            if ($effect->isPositive()) {
                $receipts[] = $row;
                $totalIn = $totalIn->plus($effect);
            } else {
                $payments[] = $row;
                $totalOut = $totalOut->minus($effect);
            }
        }

        $opening = $closing = Money::of('0');
        $balances = [];
        foreach ($this->run('money_balances', $params) as $b) {
            $opening = $opening->plus(Money::of($b['opening']));
            $closing = $closing->plus(Money::of($b['closing']));
            $balances[] = ['code' => $b['code'], 'name' => $b['name'], 'sub_type' => $b['sub_type'],
                'opening' => Money::out($b['opening']), 'closing' => Money::out($b['closing'])];
        }

        $contra = array_map(fn (array $c) => ['code' => $c['code'], 'name' => $c['name'],
            'money_in' => Money::out($c['money_in']), 'money_out' => Money::out($c['money_out'])], $this->run('contra_memo', $params));

        return [
            'receipts' => $receipts,
            'payments' => $payments,
            'contra' => $contra,
            'balances' => $balances,
            'totals' => [
                'receipts' => Money::out($totalIn), 'payments' => Money::out($totalOut), 'net' => Money::out($totalIn->minus($totalOut)),
                'opening' => Money::out($opening), 'closing' => Money::out($closing),
                // docs/08 §2 step 6: opening + receipts - payments = closing, in total.
                'balanced' => $opening->plus($totalIn)->minus($totalOut)->isEqualTo($closing) ? 'yes' : 'no',
            ],
        ];
    }

    /** @return list<array<string, string|null>> */
    public function movementsByFund(int $companyId, string $from, string $to): array
    {
        return array_map(fn (array $r) => array_merge($r, ['debit' => Money::out($r['debit']), 'credit' => Money::out($r['credit'])]),
            $this->run('movements_by_fund', ['company' => $companyId, 'from' => $from, 'to' => $to]));
    }

    /** @return list<array<string, string>> */
    public function fundBalances(int $companyId, string $asOf): array
    {
        return array_map(fn (array $f) => array_merge($f, ['balance' => Money::out($f['balance'])]),
            $this->run('fund_balances', ['company' => $companyId, 'to' => $asOf]));
    }

    /** Start of the fiscal year that contains $date; P&L accounts start from it. */
    public function yearStart(int $companyId, string $date): string
    {
        return $this->db->selectOne(
            'SELECT start_date FROM acc.fiscal_year WHERE company_id = ? AND ? BETWEEN start_date AND end_date', [$companyId, $date])?->start_date
            ?? throw LedgerException::because(LedgerException::NO_PERIOD, "no fiscal year contains {$date}");
    }
}
