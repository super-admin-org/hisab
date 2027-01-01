<?php

namespace SuperAdmin\Admin\Hisab;

use InvalidArgumentException;
use OpenHisab\Support\Money;

/** The budget of a fiscal year: an amount per ledger, for the whole year or for each month. */
final class Budgets
{
    public function __construct(private Books $books) {}

    public function of(int $yearId): ?object
    {
        return $this->books->table('budget')->where('fiscal_year_id', $yearId)->first();
    }

    /**
     * Set the budget of one ledger. An approved budget must be approved again after a change.
     *
     * @param  array<int, string|null>  $amounts  period (0: the year, 1 to 12: a month) => amount
     */
    public function save(int $yearId, int $accountId, array $amounts, string $actor): void
    {
        $this->books->write(function () use ($yearId, $accountId, $amounts, $actor) {
            $this->books->find('fiscal_year', $yearId);
            if (! $this->books->ledgers(['INCOME', 'EXPENSE'])->has($accountId)) {
                throw new InvalidArgumentException(__('Choose an income or expense ledger.'));
            }
            $budget = $this->of($yearId);
            $id = $budget->id ?? $this->books->insert('budget', ['fiscal_year_id' => $yearId, 'prepared_by' => $actor]);
            $this->books->table('budget')->where('id', $id)->update(['status' => 'DRAFT', 'prepared_by' => $actor, 'approved_by' => null]);
            $this->books->table('budget_line')->where('budget_id', $id)->where('account_id', $accountId)->delete();
            $kept = [];
            foreach ($amounts as $period => $amount) {
                $amount = $this->books->amount($amount, zero: true);
                if ($period >= 0 && $period <= 12 && ! Money::of($amount)->isZero()) {
                    $kept[$period] = $amount;
                }
            }
            if (isset($kept[0]) && count($kept) > 1) {
                throw new InvalidArgumentException(__('Give one amount for the year, or amounts for the months, not both.'));
            }
            foreach ($kept as $period => $amount) {
                $this->books->add('budget_line', ['budget_id' => $id, 'account_id' => $accountId, 'period_no' => $period, 'amount' => $amount]);
            }
            $this->books->audit('budget', $id, 'UPDATE', null, ['account' => $this->books->code('account', $accountId), 'amounts' => $kept], $actor);
        });
    }

    public function approve(int $yearId, string $actor): void
    {
        $this->books->write(function () use ($yearId, $actor) {
            $budget = $this->of($yearId) ?? abort(404);
            $this->books->assertSecondPerson($budget->prepared_by, $actor);
            $this->books->table('budget')->where('id', $budget->id)->update(['status' => 'APPROVED', 'approved_by' => $actor]);
            $this->books->audit('budget', $budget->id, 'APPROVE', null, null, $actor);
        });
    }

    /** @return array<int, array<int, string>> ledger id => period => amount */
    public function lines(int $budgetId): array
    {
        $lines = [];
        foreach ($this->books->table('budget_line')->where('budget_id', $budgetId)->orderBy('period_no')->get() as $l) {
            $lines[(int) $l->account_id][(int) $l->period_no] = Money::out($l->amount);
        }

        return $lines;
    }

    /** @return array{budget: string, spent: string}|null when this expense goes over the approved budget of the year */
    public function over(int $accountId, string $date, string $amount): ?array
    {
        $period = $this->books->period($date);
        $budget = $period === null ? null : $this->of((int) $period->fiscal_year_id);
        if ($budget === null || $budget->status !== 'APPROVED') {
            return null;
        }
        $year = Books::sum($this->lines((int) $budget->id)[$accountId] ?? []);
        $spent = Money::of($this->movements($period->year_start, $period->year_end)[$accountId] ?? '0');
        if (! $year->isPositive() || ! $spent->plus(Money::of($amount))->isGreaterThan($year)) {
            return null;
        }

        return ['budget' => Money::out($year), 'spent' => Money::out($spent)];
    }

    /** @return array<int, string> ledger id => debit less credit, without opening and closing vouchers */
    public function movements(string $from, string $to): array
    {
        $rows = $this->books->db->select(
            "SELECT l.account_id, SUM(l.debit - l.credit) AS net FROM acc.journal_line l JOIN acc.journal_entry e ON e.id = l.entry_id
             JOIN acc.voucher_type t ON t.id = e.voucher_type_id
             WHERE e.company_id = ? AND e.status IN ('POSTED', 'REVERSED') AND e.voucher_date BETWEEN ? AND ? AND t.nature NOT IN ('OPENING', 'CLOSING')
             GROUP BY l.account_id", [$this->books->id(), $from, $to]);

        return array_map(fn ($v) => Money::out($v), array_column($rows, 'net', 'account_id'));
    }
}
