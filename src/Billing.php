<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OpenHisab\Support\Money;

/**
 * Rent, fees and other dues. A plan says what a party owes each month. Dues are a list of their own: the books change
 * only when the money comes in.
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
            foreach ($plans->groupBy(fn ($p) => $p->party_id.'-'.$p->head_id) as $group) {
                // Two plans of one party for one head (two flats, say) make one due.
                $key = ['party_id' => $group[0]->party_id, 'head_id' => $group[0]->head_id, 'month' => $month];
                if ($this->books->table('charge_demand')->where($key)->exists()) {
                    continue;
                }
                $day = $group[0]->due_day;
                $this->books->insert('charge_demand', $key + [
                    'amount' => Money::db(Books::sum($group->pluck('amount'))), 'due_date' => $day === null ? $to : substr($from, 0, 8).sprintf('%02d', $day),
                ]);
                $made++;
            }
            if ($made > 0) {
                $this->books->audit('charge_demand', $month, 'CREATE', null, ['count' => $made], $actor);
            }

            return $made;
        });
    }

    /** Use a posted entry to pay its party's open dues: the month of the bill first, then the oldest. */
    public function settle(int $entryId): void
    {
        $entry = $this->books->find('entry', $entryId);
        $heads = $this->books->table('charge_head')->where('template_id', $entry->template_id)->pluck('id');
        if ($entry->party_id === null || $heads->isEmpty()) {
            return;
        }
        $left = Money::of($entry->amount);
        $open = $this->books->table('charge_demand')->where('party_id', $entry->party_id)->whereIn('head_id', $heads)->whereIn('status', ['OPEN', 'PARTIAL'])
            ->orderBy('month')->orderBy('id')->get()->sortBy(fn ($d) => $d->month === $entry->bill_month ? 0 : 1);
        foreach ($open as $demand) {
            $due = self::due($demand);
            $take = $left->isLessThan($due) ? $left : $due;
            if (! $take->isPositive()) {
                continue;
            }
            $this->books->add('demand_allocation', ['entry_id' => $entryId, 'demand_id' => $demand->id, 'amount' => Money::db($take)]);
            $this->refresh((int) $demand->id);
            $left = $left->minus($take);
        }
    }

    /** The entry was cancelled: what it paid is due again. */
    public function release(int $entryId): void
    {
        $demands = $this->books->table('demand_allocation')->where('entry_id', $entryId)->pluck('demand_id');
        $this->books->table('demand_allocation')->where('entry_id', $entryId)->delete();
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
            $waived = Money::db(Money::of($demand->waived)->plus(Money::of($amount)));
            $this->books->table('charge_demand')->where('id', $id)->update(['waived' => $waived, 'waive_reason' => $reason]);
            $this->refresh($id);
            $this->books->audit('charge_demand', $id, 'WAIVE', null, ['amount' => $amount, 'reason' => $reason], $actor);
        });
    }

    public function cancel(int $id, string $actor): void
    {
        $this->books->write(function () use ($id, $actor) {
            if (Money::of($this->books->find('charge_demand', $id)->paid)->isPositive()) {
                throw new InvalidArgumentException(__('Money was received for this. Cancel that entry first.'));
            }
            $this->books->table('charge_demand')->where('id', $id)->update(['status' => 'CANCELLED']);
            $this->books->audit('charge_demand', $id, 'CANCEL', null, null, $actor);
        });
    }

    public static function due(object $demand)
    {
        return Money::of($demand->amount)->minus(Money::of($demand->paid))->minus(Money::of($demand->waived));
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
