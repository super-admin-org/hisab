<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenHisab\Ledger;
use OpenHisab\Support\Money;

/** The steps that finish a month: nothing waiting, cash counted, bank checked, warnings read, books checked, locked. */
final class MonthClose
{
    public function __construct(private Books $books, private Ledger $ledger, private Reports $reports) {}

    /** The first month that is open and over, else this month. */
    public function next(): string
    {
        $row = $this->books->db->selectOne(
            "SELECT p.start_date FROM acc.fiscal_period p JOIN acc.fiscal_year y ON y.id = p.fiscal_year_id
             WHERE y.company_id = ? AND p.period_no BETWEEN 1 AND 12 AND p.status = 'OPEN' AND p.end_date < ? ORDER BY p.start_date LIMIT 1",
            [$this->books->id(), now()->toDateString()]);

        return substr($row->start_date ?? now()->toDateString(), 0, 7);
    }

    /** @return array<string, mixed> */
    public function state(string $month): array
    {
        [$from, $to] = Books::monthRange($month);
        $b = $this->books;
        $row = $b->table('month_close')->where('month', $month)->first();
        $status = $b->period($from)->status ?? null;
        $waiting = $b->table('entry')->whereBetween('entry_date', [$from, $to])->whereIn('status', ['SUBMITTED', 'RETURNED'])->count()
            + $b->table('journal_entry')->whereBetween('voucher_date', [$from, $to])->whereIn('status', ['DRAFT', 'SUBMITTED', 'APPROVED'])->count();
        $balances = fn (string $type) => $b->moneyAccounts($type)->map(fn ($name, $id) => ['name' => $name, 'balance' => $b->balance($b->code('account', $id), $to)]);
        $cash = $balances('CASH');
        $warnings = $b->table('entry')->whereBetween('entry_date', [$from, $to])->where('status', 'POSTED')->whereNotNull('warnings')->get(['id', 'voucher_no', 'narration', 'warnings', 'created_by']);
        $book = Money::out(Books::sum($cash->pluck('balance')));
        // A count made before the last entry of the month says nothing about the balance now.
        $counted = ($row->cash_at ?? null) !== null && Money::of($row->cash_book)->isEqualTo(Money::of($book));
        $done = [
            'waiting' => $waiting === 0, 'cash' => $counted, 'bank' => ($row->bank_at ?? null) !== null,
            'warnings' => $warnings->isEmpty() || ($row->warnings_at ?? null) !== null, 'checks' => ($row->checks_at ?? null) !== null && (int) $row->findings === 0,
        ];

        return [
            'month' => $month, 'from' => $from, 'to' => $to, 'row' => $row, 'status' => $status, 'waiting' => $waiting, 'cash' => $cash, 'bank' => $balances('BANK'),
            'book' => $book, 'warnings' => $warnings, 'done' => $done, 'ready' => ! in_array(false, $done, true), 'approved' => ($row->approved_at ?? null) !== null,
            'compared' => isset($row->compared) ? json_decode($row->compared, true) : null,
            'published' => $b->table('published_statement')->where('month', $month)->where('is_current', true)->first(),
        ];
    }

    public function step(string $month, string $step, array $data, string $actor): void
    {
        $this->books->write(function () use ($month, $step, $data, $actor) {
            $state = $this->state($month);
            if ($state['status'] === null) {
                throw new InvalidArgumentException(__('No fiscal year covers this month.'));
            }
            if ($state['status'] === 'LOCKED' || ($step !== 'approved' && $state['status'] !== 'OPEN')) {
                throw new InvalidArgumentException(__('This month is closed.'));
            }
            $set = [$step.'_by' => $actor, $step.'_at' => $this->books->db->nowUtc()];
            switch ($step) {
                case 'cash':
                    $set += ['cash_counted' => $this->books->amount($data['counted'] ?? null, zero: true), 'cash_book' => $state['book']];
                    break;
                case 'checks':
                    $set['findings'] = array_sum(array_map('count', $this->ledger->integrityChecks($this->books->id(), $state['to'])));
                    break;
                case 'approved':
                    $set['approved_note'] = $data['note'] ?? null;
                    break;
                case 'compared':
                    // The figures of the old books, for the months in which both are kept.
                    $ours = $this->ledger->receiptsAndPayments($this->books->id(), $state['from'], $state['to'])['totals'];
                    $compared = [];
                    foreach (['receipts', 'payments', 'closing'] as $key) {
                        $compared[$key] = ['theirs' => Money::out($this->books->amount($data[$key] ?? null, zero: true)), 'ours' => $ours[$key]];
                    }
                    $set = ['compared' => json_encode($compared)];
            }
            $this->books->db->table('month_close')->updateOrInsert(['company_id' => $this->books->id(), 'month' => $month], $set);
            $this->books->audit('month_close', $month, strtoupper($step), null, array_diff_key($set, ['compared' => 1]), $actor);
        });
    }

    /** SOFT_LOCK when the steps are done, LOCKED when the month is approved too. */
    public function lock(string $month, string $level, string $actor): void
    {
        $this->books->write(function () use ($month, $level, $actor) {
            $state = $this->state($month);
            if ($level === 'SOFT_LOCK' ? $state['status'] !== 'OPEN' || ! $state['ready'] : $state['status'] !== 'SOFT_LOCK' || ! $state['approved']) {
                throw new InvalidArgumentException(__('Finish the steps before this one first.'));
            }
            $period = $this->books->period($state['from']);
            $this->ledger->lockPeriod($this->books->id(), $period->year_code, (int) $period->period_no, $level, $actor);
            $this->books->table('month_close')->where('month', $month)->update(['reopened_at' => null]);
        });
    }

    /** Open a closed month again. All its steps must be done again. */
    public function reopen(string $month, string $reason, string $actor): void
    {
        $this->books->write(function () use ($month, $reason, $actor) {
            $state = $this->state($month);
            if (! in_array($state['status'], ['SOFT_LOCK', 'LOCKED'], true)) {
                throw new InvalidArgumentException(__('This month is open.'));
            }
            $period = $this->books->period($state['from']);
            if ($period->year_status !== 'OPEN' || $period->locked_by === 'system:go-live') {
                throw new InvalidArgumentException(__('This month cannot be opened: its year is closed, or the books start later.'));
            }
            $this->ledger->unlockPeriod($this->books->id(), $period->year_code, (int) $period->period_no, $actor);
            $clear = ['cash_counted' => null, 'cash_book' => null, 'findings' => null, 'approved_note' => null];
            foreach (['cash', 'bank', 'warnings', 'checks', 'approved'] as $step) {
                $clear += [$step.'_by' => null, $step.'_at' => null];
            }
            $this->books->db->table('month_close')->updateOrInsert(['company_id' => $this->books->id(), 'month' => $month], $clear + ['reopened_at' => $this->books->db->nowUtc()]);
            $this->books->audit('month_close', $month, 'REOPEN', $state['row'] === null ? null : array_diff_key((array) $state['row'], ['compared' => 1]), ['reason' => $reason], $actor);
        });
    }

    /** Publish the monthly statement as it is now. A later version replaces it. Returns its code. */
    public function publish(string $month, string $actor): string
    {
        return $this->books->write(function () use ($month, $actor) {
            [$from, $to] = Books::monthRange($month);
            if (! in_array($this->books->period($from)->status ?? null, ['SOFT_LOCK', 'LOCKED'], true)) {
                throw new InvalidArgumentException(__('Close the month before you publish it.'));
            }
            $old = $this->books->table('published_statement')->where('month', $month);
            $version = (int) (clone $old)->max('version') + 1;
            $old->update(['is_current' => false]);
            $code = Str::lower(Str::random(24));
            $this->books->insert('published_statement', [
                'month' => $month, 'version' => $version, 'code' => $code, 'published_by' => $actor, 'published_at' => $this->books->db->nowUtc(),
                'snapshot' => json_encode($this->statement($from, $to), JSON_UNESCAPED_UNICODE),
            ]);
            $this->books->audit('published_statement', $month, 'PUBLISH', null, ['version' => $version], $actor);

            return $code;
        });
    }

    /** The company's own layout when it chose one, else the monthly statement. */
    private function statement(string $from, string $to): array
    {
        $layout = app(Layouts::class)->find((int) $this->books->setting('statement_layout'));

        return $layout === null ? $this->reports->make('monthly', ['from' => $from, 'to' => $to]) : app(Layouts::class)->document($layout, $from, $to);
    }

    public function withdraw(string $month, string $actor): void
    {
        $this->books->write(function () use ($month, $actor) {
            $this->books->table('published_statement')->where('month', $month)->update(['is_current' => false]);
            $this->books->audit('published_statement', $month, 'WITHDRAW', null, null, $actor);
        });
    }
}
