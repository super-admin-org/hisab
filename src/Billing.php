<?php

namespace SuperAdmin\Admin\Hisab;

use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OpenHisab\Support\Money;

/**
 * Rent, fees and other dues. A plan says what a party owes each month. Dues are income when the money comes in, or in
 * the month they are for: then each due is a voucher of its own, and the money pays what the party owes.
 *
 * The choice may change at any time. A due keeps the way it was made, so old and new ones live side by side.
 */
final class Billing
{
    public function __construct(private Books $books) {}

    /** Add a plan. It ends the running plan of the same party, head and note: that is how a rent goes up. */
    public function plan(int $head, int $party, string $amount, string $from, ?string $to, ?string $note): int
    {
        $same = $this->books->table('charge_plan')->where('head_id', $head)->where('party_id', $party)
            ->where(fn ($q) => $note === null ? $q->whereNull('note') : $q->where('note', $note));
        if ((clone $same)->where('effective_from', $from)->exists()) {
            throw new InvalidArgumentException(__('There is a plan from this day already.'));
        }
        (clone $same)->where('effective_from', '<', $from)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->update(['effective_to' => Carbon::parse($from)->subDay()->toDateString()]);

        return $this->books->insert('charge_plan', [
            'head_id' => $head, 'party_id' => $party, 'amount' => $amount, 'effective_from' => $from, 'effective_to' => $to, 'note' => $note,
        ]);
    }

    /** Make the dues of a month from the plans. Safe to run again. Returns how many are new. */
    public function run(string $month, string $actor): int
    {
        [$from, $to] = Books::monthRange($month);

        return $this->books->write(function () use ($month, $from, $to, $actor) {
            $db = $this->books->db;
            $plans = $this->books->table('charge_plan as p')->join($db->name('charge_head as h'), 'h.id', '=', 'p.head_id')->join($db->name('party as r'), 'r.id', '=', 'p.party_id')
                ->where('h.is_active', true)->where('r.is_active', true)->where('p.effective_from', '<=', $to)
                ->where(fn ($q) => $q->whereNull('p.effective_to')->orWhere('p.effective_to', '>=', $from))
                ->orderBy('p.id')->get(['p.*', 'h.due_day']);
            $made = 0;
            $book = $this->inMonth();
            foreach ($plans->groupBy(fn ($p) => $p->party_id.'-'.$p->head_id) as $group) {
                // Two plans of one party for one head (two flats, say) make one due.
                $key = ['party_id' => $group[0]->party_id, 'head_id' => $group[0]->head_id, 'month' => $month];
                if ($this->books->table('charge_demand')->where($key)->exists()) {
                    continue;
                }
                $day = $group[0]->due_day;
                $id = $this->books->insert('charge_demand', $key + [
                    'amount' => Money::db(Books::sum($group->pluck('amount'))), 'due_date' => $day === null ? $to : substr($from, 0, 8).sprintf('%02d', $day),
                ]);
                if ($book) {
                    $this->book($id, $actor);
                }
                $made++;
            }
            if ($made > 0) {
                $this->books->audit('charge_demand', $month, 'CREATE', null, ['count' => $made], $actor);
            }

            return $made;
        });
    }

    /**
     * How the money of an entry pays its party's open dues: the month of the bill first, then the oldest. Money for
     * dues in the books, and money paid in advance for such dues, goes to what the party owes instead of to income.
     *
     * @return array{demands: array<int, BigDecimal>, receivables: array<string, BigDecimal>} by demand id, and by ledger code
     */
    public function share(object $entry): array
    {
        $share = ['demands' => [], 'receivables' => []];
        $heads = $this->books->table('charge_head')->where('template_id', $entry->template_id)->pluck('id');
        if ($entry->party_id === null || $heads->isEmpty()) {
            return $share;
        }
        $left = Money::of($entry->amount);
        $owe = function (string $account, BigDecimal $amount) use (&$share) {
            $share['receivables'][$account] = ($share['receivables'][$account] ?? BigDecimal::zero())->plus($amount);
        };
        $open = $this->books->table('charge_demand')->where('party_id', $entry->party_id)->whereIn('head_id', $heads)->whereIn('status', ['OPEN', 'PARTIAL'])
            ->orderBy('month')->orderBy('id')->get()->sortBy(fn ($d) => $d->month === $entry->bill_month ? 0 : 1);
        $booked = $this->booked($open->pluck('id')->all());
        foreach ($open as $demand) {
            $due = self::due($demand);
            $take = $left->isLessThan($due) ? $left : $due;
            if (! $take->isPositive()) {
                continue;
            }
            $share['demands'][(int) $demand->id] = $take;
            if (isset($booked[$demand->id])) {
                $owe($this->books->code('account', $booked[$demand->id]->receivable_id), $take);
            }
            $left = $left->minus($take);
        }
        // Only a party with a running plan will owe something to set an advance against.
        if ($left->isPositive() && $this->inMonth() && $this->books->table('charge_plan')->where('party_id', $entry->party_id)->whereIn('head_id', $heads)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $entry->entry_date))->exists()) {
            $owe($this->receivable((int) $entry->party_id)->code, $left);
        }

        return $share;
    }

    /** The entry is posted: mark the dues it paid. */
    public function settle(int $entryId, array $share): void
    {
        foreach ($share['demands'] as $demand => $amount) {
            $this->allocate($entryId, $demand, $amount);
        }
        if ($share['receivables'] !== []) {
            $this->books->add('entry_receivable', ['entry_id' => $entryId, 'amount' => Money::db(Books::sum($share['receivables']))]);
        }
    }

    /** The entry was cancelled: what it paid is due again. */
    public function release(int $entryId): void
    {
        $demands = $this->books->table('demand_allocation')->where('entry_id', $entryId)->pluck('demand_id');
        $this->books->table('demand_allocation')->where('entry_id', $entryId)->delete();
        $this->books->table('entry_receivable')->where('entry_id', $entryId)->delete();
        foreach ($demands as $id) {
            $this->refresh((int) $id);
        }
    }

    public function waive(int $id, string $amount, string $reason, string $actor): void
    {
        $this->books->write(function () use ($id, $amount, $reason, $actor) {
            $demand = $this->books->find('charge_demand', $id);
            $amount = $this->books->amount($amount);
            if (! in_array($demand->status, ['OPEN', 'PARTIAL'], true) || Money::of($amount)->isGreaterThan(self::due($demand))) {
                throw new InvalidArgumentException(__('You cannot waive more than what is due.'));
            }
            $this->credit($demand, 'WAIVE', $amount, $reason, $actor);
            $waived = Money::db(Money::of($demand->waived)->plus(Money::of($amount)));
            $this->books->table('charge_demand')->where('id', $id)->update(['waived' => $waived, 'waive_reason' => $reason]);
            $this->refresh($id);
            $this->books->audit('charge_demand', $id, 'WAIVE', null, ['amount' => $amount, 'reason' => $reason], $actor);
        });
    }

    public function cancel(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            $demand = $this->books->find('charge_demand', $id);
            if (Money::of($demand->paid)->isPositive()) {
                throw new InvalidArgumentException(__('Money was received for this. Cancel that entry first.'));
            }
            if ($demand->status === 'CANCELLED') {
                return;
            }
            $this->credit($demand, 'CANCEL', Money::db(self::due($demand)), __('Cancelled'), $actor);
            $this->books->table('charge_demand')->where('id', $id)->update(['status' => 'CANCELLED']);
            $this->books->audit('charge_demand', $id, 'CANCEL', null, null, $actor);
        });
    }

    public static function due(object $demand)
    {
        return Money::of($demand->amount)->minus(Money::of($demand->paid))->minus(Money::of($demand->waived));
    }

    // --- dues in the books ------------------------------------------------------------------------------------

    private function inMonth(): bool
    {
        return $this->books->setting('dues_mode') === 'ACCRUE';
    }

    /** @return array<int, object> demand id => the voucher that put it in the books */
    public function booked(array $demands): array
    {
        return $this->books->table('demand_voucher')->where('kind', 'DEMAND')->whereIn('demand_id', $demands)->get()->keyBy('demand_id')->all();
    }

    /** The ledger for what a party owes: the one of its type, else the one for everybody. */
    private function receivable(int $party): object
    {
        $type = $this->books->find('party', $party)->party_type;

        return $this->books->table('account')->where('class', 'ASSET')->where('sub_type', 'RECEIVABLE')->where('is_group', false)->where('is_active', true)->orderBy('code')->get()
            ->filter(fn ($a) => ! $a->is_control || $a->party_type === $type)->sortBy(fn ($a) => $a->is_control ? 0 : 1)->first()
            ?? throw new InvalidArgumentException(__('The chart has no ledger for what this party owes.'));
    }

    /** Put a new due in the books, and set earlier advances of the party against it. */
    private function book(int $id, string $actor): void
    {
        $b = $this->books;
        $demand = $b->find('charge_demand', $id);
        $head = $b->find('charge_head', $demand->head_id);
        $template = $b->find('entry_template', $head->template_id);
        $ledgers = (object) [
            'receivable_id' => $this->receivable((int) $demand->party_id)->id, 'income_id' => $template->account_id,
            'fund_id' => $b->company()->fund_accounting ? $template->fund_id ?? $b->defaultFund() : null,
        ];
        $this->voucher($demand, $ledgers, 'DEMAND', 'due-'.$id, $demand->due_date, Money::db(Money::of($demand->amount)), $head->name.', '.$demand->month, $actor);

        $db = $b->db;
        $advances = $b->table('entry_receivable as r')->join($db->name('entry as e'), 'e.id', '=', 'r.entry_id')->where('e.party_id', $demand->party_id)
            ->where('e.template_id', $head->template_id)->where('e.status', 'POSTED')->orderBy('e.entry_date')->orderBy('e.id')->get(['e.id', 'r.amount']);
        $left = Money::of($demand->amount);
        foreach ($advances as $entry) {
            $used = $b->table('demand_allocation as a')->where('a.entry_id', $entry->id)
                ->whereIn('a.demand_id', $b->table('demand_voucher')->where('kind', 'DEMAND')->select('demand_id'))->pluck('a.amount');
            $free = Money::of($entry->amount)->minus(Books::sum($used));
            $take = $free->isLessThan($left) ? $free : $left;
            if ($take->isPositive()) {
                $this->allocate((int) $entry->id, $id, $take);
                $left = $left->minus($take);
            }
        }
    }

    /** Take a part of a due out of the books again. A due that was never in them needs nothing. */
    private function credit(object $demand, string $kind, string $amount, string $reason, string $actor): void
    {
        $booked = $this->booked([$demand->id])[$demand->id] ?? null;
        if ($booked === null || Money::of($amount)->isZero()) {
            return;
        }
        $done = $this->books->table('demand_voucher')->where('demand_id', $demand->id)->count();
        // A due made by mistake goes with its own date while its month is open. A waiver counts from the day it is given.
        $open = ($this->books->period($demand->due_date)->status ?? null) === 'OPEN';
        $date = $kind === 'CANCEL' && $open ? $demand->due_date : max(now()->toDateString(), (string) $demand->due_date);
        $this->voucher($demand, $booked, $kind, 'due-'.$demand->id.'-'.$done, $date, $amount, $reason, $actor);
    }

    private function voucher(object $demand, object $ledgers, string $kind, string $key, string $date, string $amount, string $text, string $actor): void
    {
        $b = $this->books;
        $voucher = $b->post([
            'event' => $kind === 'DEMAND' ? 'BILL.DEMAND' : 'BILL.WAIVER', 'idempotencyKey' => $key, 'date' => $date, 'narration' => mb_substr($text, 0, 200),
            'party' => $b->code('party', $demand->party_id), 'receivable' => $b->code('account', $ledgers->receivable_id), 'dueDate' => $demand->due_date,
            'sourceDocType' => 'charge_demand', 'sourceDocId' => (string) $demand->id,
            'lines' => [array_filter(['account' => $b->code('account', $ledgers->income_id), 'amount' => $amount, 'fund' => $b->code('fund', $ledgers->fund_id), 'demandRef' => 'DUE-'.$demand->id], fn ($v) => $v !== null)],
        ], $actor);
        $b->insert('demand_voucher', [
            'demand_id' => $demand->id, 'kind' => $kind, 'journal_entry_id' => $voucher->id, 'voucher_no' => $voucher->number,
            'receivable_id' => $ledgers->receivable_id, 'income_id' => $ledgers->income_id, 'fund_id' => $ledgers->fund_id,
        ]);
    }

    private function allocate(int $entry, int $demand, BigDecimal $amount): void
    {
        $this->books->add('demand_allocation', ['entry_id' => $entry, 'demand_id' => $demand, 'amount' => Money::db($amount)]);
        $this->refresh($demand);
    }

    private function refresh(int $id): void
    {
        $demand = $this->books->find('charge_demand', $id);
        $demand->paid = Money::db(Books::sum($this->books->table('demand_allocation')->where('demand_id', $id)->pluck('amount')));
        $paid = Money::of($demand->paid)->isPositive();
        $status = match (true) {
            $demand->status === 'CANCELLED' => 'CANCELLED',
            ! self::due($demand)->isPositive() => $paid ? 'PAID' : 'WAIVED',
            $paid || Money::of($demand->waived)->isPositive() => 'PARTIAL',
            default => 'OPEN',
        };
        $this->books->table('charge_demand')->where('id', $id)->update(['paid' => $demand->paid, 'status' => $status]);
    }
}
