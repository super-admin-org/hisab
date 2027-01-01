<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use OpenHisab\Ledger;
use OpenHisab\Support\Money;

/**
 * Monthly salaries: a run is made from the staff and their pay, checked, approved by another user and paid. In mode
 * ACCRUE the salaries are booked as payable first, and paid later.
 */
final class Payroll
{
    public function __construct(private Books $books, private Ledger $ledger) {}

    public function components(): Collection
    {
        return $this->books->table('pay_component')->where('is_active', true)->orderBy('sort')->orderBy('id')->get();
    }

    /** Everyone who works in the month. */
    public function staff(string $month): Collection
    {
        [$from, $to] = Books::monthRange($month);

        return $this->employees()->where('p.is_active', true)
            ->where(fn ($q) => $q->whereNull('e.join_date')->orWhere('e.join_date', '<=', $to))
            ->where(fn ($q) => $q->whereNull('e.leave_date')->orWhere('e.leave_date', '>=', $from))->get();
    }

    /** Set what an employee earns from a day on. Earlier months keep their pay. */
    public function setPay(int $party, int $component, string $amount, string $from): void
    {
        $this->books->db->table('pay_structure')->updateOrInsert(
            ['company_id' => $this->books->id(), 'party_id' => $party, 'component_id' => $component, 'effective_from' => $from], ['amount' => $amount]);
    }

    /** The fixed pay of an employee on a day: component id => amount. */
    public function pay(int $party, string $date): array
    {
        return $this->books->table('pay_structure')->where('party_id', $party)->where('effective_from', '<=', $date)
            ->orderBy('effective_from')->pluck('amount', 'component_id')->all();
    }

    public function create(string $month, ?int $money, ?int $fund, string $actor): int
    {
        Books::monthRange($month);

        return $this->books->write(function () use ($month, $money, $fund, $actor) {
            if ($this->components()->isEmpty()) {
                throw new InvalidArgumentException(__('Add the pay components first.'));
            }
            $runs = $this->books->table('payroll_run')->where('month', $month);
            // A second run is for what the first left out, so it starts empty.
            $first = ! (clone $runs)->where('status', '<>', 'CANCELLED')->exists();
            $id = $this->books->insert('payroll_run', [
                'month' => $month, 'run_no' => (int) $runs->max('run_no') + 1, 'status' => 'DRAFT', 'mode' => $this->books->setting('payroll_mode'),
                'money_account_id' => $money ?? $this->books->moneyAccounts()->keys()->first(), 'fund_id' => $fund ?? $this->books->defaultFund(), 'prepared_by' => $actor,
            ]);
            foreach ($first ? $this->staff($month) : [] as $employee) {
                $this->addLine($id, $month, $employee);
            }
            $this->books->audit('payroll_run', $id, 'CREATE', null, ['month' => $month], $actor);

            return $id;
        });
    }

    /**
     * Save the amounts of a draft.
     *
     * @param  array<int|string, array<int|string, string|null>>  $amounts  line id => component id => amount
     * @param  list<int|string>  $remove  line ids
     */
    public function save(int $id, array $amounts, array $remove, ?int $add): void
    {
        $this->books->write(function () use ($id, $amounts, $remove, $add) {
            $run = $this->in($id, ['DRAFT']);
            foreach ($this->books->table('payroll_line')->where('run_id', $id)->get() as $line) {
                if (in_array((string) $line->id, array_map('strval', $remove), true)) {
                    $this->books->table('payroll_amount')->where('line_id', $line->id)->delete();
                    $this->books->table('payroll_line')->where('id', $line->id)->delete();
                } elseif (isset($amounts[$line->id]) && is_array($amounts[$line->id])) {
                    $given = array_map(fn ($v) => $this->books->amount($v, zero: true), $amounts[$line->id]);
                    $this->write($line->id, $run->month, $this->employees()->where('e.party_id', $line->party_id)->first(), $given);
                }
            }
            if ($add !== null) {
                $employee = $this->employees()->where('e.party_id', $add)->first() ?? abort(404);
                if ($this->books->table('payroll_line')->where('run_id', $id)->where('party_id', $add)->exists()) {
                    throw new InvalidArgumentException(__('This employee is in the run already.'));
                }
                $this->addLine($id, $run->month, $employee);
            }
        });
    }

    public function submit(int $id, string $actor): void
    {
        $this->move($id, ['DRAFT'], 'SUBMITTED', 'SUBMIT', $actor, function () use ($id, $actor) {
            if (! $this->total($id)->isPositive()) {
                throw new InvalidArgumentException(__('There is nothing to pay in this run.'));
            }

            return ['prepared_by' => $actor, 'return_comment' => null];
        });
    }

    public function approve(int $id, string $actor): void
    {
        $this->move($id, ['SUBMITTED'], 'APPROVED', 'APPROVE', $actor, function (object $run) use ($actor) {
            $this->books->assertSecondPerson($run->prepared_by, $actor);

            return ['approved_by' => $actor];
        });
    }

    public function giveBack(int $id, string $comment, string $actor): void
    {
        $this->move($id, ['SUBMITTED'], 'DRAFT', 'RETURN', $actor, fn () => ['return_comment' => $comment]);
    }

    /** Book the salaries as payable on the last day of the month. */
    public function accrue(int $id, string $actor): void
    {
        $this->move($id, ['APPROVED'], 'ACCRUED', 'ACCRUE', $actor, function (object $run) {
            if ($run->mode !== 'ACCRUE') {
                throw new InvalidArgumentException(__('This run is booked when it is paid.'));
            }
            $voucher = $this->books->post($this->event($run, 'PAY.ACCRUE', Books::monthRange($run->month)[1]) + ['payableAccount' => $this->payable()], $run->prepared_by, $run->approved_by);

            return ['accrual_entry_id' => $voucher->id, 'accrual_no' => $voucher->number];
        });
    }

    public function payOut(int $id, string $date, int $money, ?string $instrument, string $actor): void
    {
        $this->move($id, ['APPROVED', 'ACCRUED'], 'PAID', 'PAY', $actor, function (object $run) use ($date, $money, $instrument) {
            if ($run->mode === 'ACCRUE' && $run->status !== 'ACCRUED') {
                throw new InvalidArgumentException(__('Book the salaries first.'));
            }
            if (! $this->books->moneyAccounts()->has($money)) {
                throw new InvalidArgumentException(__('Choose a cash or bank account.'));
            }
            $run->money_account_id = $money;
            $event = $run->mode === 'ACCRUE'
                ? ['components' => null, 'payableAccount' => $this->payable()] + $this->event($run, 'PAY.PAYMENT', $date)
                : $this->event($run, 'PAY.SALARY_CASH', $date);
            if ($instrument !== null) {
                $event['instrument'] = ['type' => 'CHEQUE', 'no' => $instrument];
            }
            $voucher = $this->books->post($event, $run->prepared_by, $run->approved_by);

            return ['payment_entry_id' => $voucher->id, 'payment_no' => $voucher->number, 'pay_date' => $date, 'money_account_id' => $money];
        });
    }

    /** Cancel a run. What it posted is reversed, so the month can be run again. */
    public function cancel(int $id, string $reason, string $actor): void
    {
        $this->move($id, ['DRAFT', 'SUBMITTED', 'APPROVED', 'ACCRUED', 'PAID'], 'CANCELLED', 'CANCEL', $actor, function (object $run) use ($reason, $actor) {
            $posted = array_filter([$run->payment_entry_id, $run->accrual_entry_id]);
            if ($posted !== []) {
                $this->books->assertSecondPerson($run->prepared_by, $actor);
            }
            foreach ($posted as $entry) {
                $date = $this->books->table('journal_entry')->where('id', $entry)->value('voucher_date');
                $open = ($this->books->period($date)->status ?? null) === 'OPEN';
                $this->ledger->reverseAndPost((int) $entry, $open ? $date : now()->toDateString(), $reason, $actor);
            }

            return ['return_comment' => $reason];
        });
    }

    /** @return array{lines: Collection, components: Collection, amounts: array, totals: array, total: string} the salary sheet */
    public function sheet(int $id): array
    {
        $lines = $this->books->table('payroll_line')->where('run_id', $id)->orderBy('sort')->orderBy('id')->get();
        $amounts = [];
        foreach ($this->books->table('payroll_amount')->whereIn('line_id', $lines->pluck('id'))->get() as $a) {
            $amounts[$a->line_id][$a->component_id] = Money::out($a->amount);
        }
        $components = $this->books->table('pay_component')->orderBy('sort')->orderBy('id')->get()
            ->filter(fn ($c) => $c->is_active || array_filter($amounts, fn ($row) => isset($row[$c->id])) !== [])->values();

        return [
            'lines' => $lines, 'components' => $components, 'amounts' => $amounts,
            'totals' => $components->mapWithKeys(fn ($c) => [$c->id => Money::out(Books::sum(array_column(array_map(fn ($r) => ['v' => $r[$c->id] ?? '0'], $amounts), 'v')))])->all(),
            'total' => Money::out(Books::sum($lines->pluck('net'))),
        ];
    }

    public function employees()
    {
        $db = $this->books->db;

        return $this->books->table('employee as e')->join($db->name('party as p'), 'p.id', '=', 'e.party_id')
            ->leftJoin($db->name('party_detail as d'), 'd.party_id', '=', 'e.party_id')
            ->orderBy('e.sort')->orderBy('p.code')->select(['e.*', 'p.code', 'p.name', 'p.is_active', 'd.phone', 'd.custom_values']);
    }

    // --- amounts ----------------------------------------------------------------------------------------------

    private function addLine(int $run, string $month, object $employee): void
    {
        $id = $this->books->insert('payroll_line', [
            'run_id' => $run, 'party_id' => $employee->party_id, 'name' => $employee->name, 'designation' => $employee->designation, 'sort' => $employee->sort,
        ]);
        $this->write($id, $month, $employee, $this->pay((int) $employee->party_id, Books::monthRange($month)[1]));
    }

    /** Store the amounts of a line. Percentages and formulas are worked out from the others, in order. */
    private function write(int $line, string $month, object $employee, array $given): void
    {
        $components = $this->components();
        [$from, $to] = Books::monthRange($month);
        $days = Carbon::parse($to)->day;
        $worked = max(0, (int) substr(min($to, $employee->leave_date ?? $to), 8) - (int) substr(max($from, $employee->join_date ?? $from), 8) + 1);

        $values = $components->mapWithKeys(fn ($c) => [$c->code => in_array($c->calc, ['FIXED', 'ONE_OFF'], true) ? Money::of($given[$c->id] ?? '0') : Money::of('0')])->all();
        $sums = ['EARNING' => Money::of('0'), 'DEDUCTION' => Money::of('0')];
        $this->books->table('payroll_amount')->where('line_id', $line)->delete();
        foreach ($components as $c) {
            if ($c->calc === 'PERCENT') {
                $values[$c->code] = Money::divide(($values[$c->base_code] ?? Money::of('0'))->multipliedBy(Money::of($c->rate)), Money::of('100'));
            } elseif ($c->calc === 'FORMULA') {
                $values[$c->code] = Formula::evaluate($c->formula, $values + ['days_worked' => $worked, 'days_in_month' => $days]);
            }
            $values[$c->code] = Money::round($values[$c->code], (int) $this->books->company()->minor_units);
            if ($values[$c->code]->isNegative()) {
                throw new InvalidArgumentException(__('":name" is below zero for :employee.', ['name' => $c->name, 'employee' => $employee->name]));
            }
            $sums[$c->kind] = $sums[$c->kind]->plus($values[$c->code]);
            $this->books->add('payroll_amount', ['line_id' => $line, 'component_id' => $c->id, 'amount' => Money::db($values[$c->code])]);
        }
        $net = $sums['EARNING']->minus($sums['DEDUCTION']);
        if ($net->isNegative()) {
            throw new InvalidArgumentException(__('The deductions of :employee are more than the pay.', ['employee' => $employee->name]));
        }
        $this->books->table('payroll_line')->where('id', $line)->update([
            'gross' => Money::db($sums['EARNING']), 'deductions' => Money::db($sums['DEDUCTION']), 'net' => Money::db($net),
        ]);
    }

    private function total(int $id)
    {
        return Books::sum($this->books->table('payroll_line')->where('run_id', $id)->pluck('net'));
    }

    private function event(object $run, string $type, string $date): array
    {
        $b = $this->books;
        $sheet = $this->sheet((int) $run->id);
        $components = $sheet['components']->map(fn ($c) => [
            'code' => $c->code, 'kind' => $c->kind, $c->kind === 'EARNING' ? 'expenseAccount' : 'liabilityAccount' => $b->code('account', $c->account_id), 'total' => $sheet['totals'][$c->id],
        ])->all();

        return [
            'event' => $type, 'idempotencyKey' => ($type === 'PAY.ACCRUE' ? 'payroll-accrue-' : 'payroll-pay-').$run->id, 'date' => $date,
            'bank' => $b->code('account', $run->money_account_id), 'fund' => $b->code('fund', $run->fund_id), 'net' => $sheet['total'], 'components' => $components,
            'narration' => __('Salaries of :month', ['month' => $run->month]), 'sourceDocType' => 'payroll_run', 'sourceDocId' => (string) $run->id,
        ];
    }

    /** The ledger for salaries that are booked but not paid. */
    private function payable(): string
    {
        return (string) ($this->books->table('account')->where('code', '220601')->where('is_active', true)->value('code')
            ?? throw new InvalidArgumentException(__('Ledger :code is missing or switched off.', ['code' => '220601'])));
    }

    // --- steps ------------------------------------------------------------------------------------------------

    private function in(int $id, array $statuses): object
    {
        $run = $this->books->find('payroll_run', $id);
        if (! in_array($run->status, $statuses, true)) {
            throw new InvalidArgumentException(__('This is not possible while the run is :status.', ['status' => __(ucfirst(strtolower($run->status)))]));
        }

        return $run;
    }

    private function move(int $id, array $from, string $to, string $action, string $actor, callable $do): void
    {
        $this->books->write(function () use ($id, $from, $to, $action, $actor, $do) {
            $run = $this->in($id, $from);
            $this->books->table('payroll_run')->where('id', $id)->update(['status' => $to] + $do($run));
            $this->books->audit('payroll_run', $id, $action, ['status' => $run->status], ['status' => $to], $actor);
        });
    }
}
