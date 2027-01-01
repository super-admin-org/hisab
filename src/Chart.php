<?php

namespace SuperAdmin\Admin\Hisab;

use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use OpenHisab\AuditLog;
use OpenHisab\HashChain;
use OpenHisab\Support\Db;
use OpenHisab\Support\Money;

/**
 * The chart of accounts of the current company: reading it with balances, and the changes a user may make.
 * Every change is written to the audit log.
 */
final class Chart
{
    public function __construct(private Db $db, private CurrentCompany $company) {}

    /** Active ledgers a voucher may use: code => "code name". */
    public function ledgers(bool $manualOnly = false): Collection
    {
        return $this->accounts()->where('is_group', false)->where('is_active', true)
            ->when($manualOnly, fn ($q) => $q->where('allow_manual', true))
            ->orderBy('code')->get(['code', 'name'])->mapWithKeys(fn ($a) => [$a->code => $a->code.' '.$a->name]);
    }

    /**
     * Every account in tree order with its depth and its balance on its normal side. A group's balance is the sum
     * of the ledgers under it.
     */
    public function tree(string $asOf): Collection
    {
        $accounts = $this->accounts()->orderBy('code')->get()->keyBy('id');
        $signed = [];
        foreach ($this->balances($asOf) as $id => $balance) {
            for ($node = $accounts[$id]; $node !== null; $node = $accounts[$node->parent_id] ?? null) {
                $signed[$node->id] = Money::of($balance)->plus($signed[$node->id] ?? BigDecimal::zero());
            }
        }

        $children = $accounts->groupBy(fn ($a) => $a->parent_id ?? 0);
        $rows = collect();
        $walk = function (int $parent, int $depth) use (&$walk, $children, $signed, $rows) {
            foreach ($children[$parent] ?? [] as $a) {
                $balance = $signed[$a->id] ?? BigDecimal::zero();
                $a->depth = $depth;
                $a->balance = Money::out($a->normal_side === 'C' ? $balance->negated() : $balance);
                $rows->push($a);
                $walk((int) $a->id, $depth + 1);
            }
        };
        $walk(0, 0);

        return $rows;
    }

    /**
     * Add a ledger under a group. Its report line, cash-flow line, normal side and rules come from the nearest
     * ordinary ledger, so the user gives only a code and a name.
     */
    public function addLedger(string $groupCode, string $code, string $name, string $actor): void
    {
        $this->change(function () use ($groupCode, $code, $name, $actor) {
            $group = $this->accounts()->where('code', $groupCode)->where('is_group', true)->first()
                ?? throw new InvalidArgumentException(__('Group :code does not exist.', ['code' => $groupCode]));
            $this->assertFree('code', $code);
            $this->assertFree('name', $name);
            $like = $this->nearestLedger($group)
                ?? throw new InvalidArgumentException(__('Group :code has no ledger to copy the report line from.', ['code' => $groupCode]));

            $id = $this->db->insertGetId('account', [
                'company_id' => $this->company->id(), 'code' => $code, 'name' => $name, 'parent_id' => $group->id, 'is_group' => false,
                'class' => $group->class, 'normal_side' => $like->normal_side, 'sub_type' => $like->sub_type,
                'fs_line_code' => $like->fs_line_code, 'cf_code' => $like->cf_code, 'cost_centre_rule' => $like->cost_centre_rule,
                'fund_rule' => $like->fund_rule,
            ]);
            $this->audit($id, 'CREATE', $actor, null, ['code' => $code, 'name' => $name, 'parent' => $groupCode]);
        });
    }

    /** Rename an account, or switch it on or off. Posted vouchers keep pointing at the same account. */
    public function update(string $code, string $name, bool $active, string $actor): void
    {
        $this->change(function () use ($code, $name, $active, $actor) {
            $account = $this->accounts()->where('code', $code)->first()
                ?? throw new InvalidArgumentException(__('Account :code does not exist.', ['code' => $code]));
            if ($name !== $account->name) {
                $this->assertFree('name', $name);
            }
            if ($account->is_active && ! $active) {
                $this->assertUnused($account);
            }
            $after = ['name' => $name, 'is_active' => $active];
            $before = ['name' => $account->name, 'is_active' => (bool) $account->is_active];
            if ($after !== $before) {
                $this->db->table('account')->where('id', $account->id)->update($after);
                $this->audit($account->id, 'UPDATE', $actor, $before, $after);
            }
        });
    }

    private function accounts()
    {
        return $this->db->table('account')->where('company_id', $this->company->id());
    }

    /**
     * Account id => debit minus credit. A reversed voucher still counts, because its reversal counts too.
     *
     * @return Collection<int, string>
     */
    private function balances(string $asOf): Collection
    {
        return collect($this->db->select(
            "SELECT l.account_id, SUM(l.debit - l.credit) AS balance
             FROM acc.journal_line l JOIN acc.journal_entry e ON e.id = l.entry_id
             WHERE e.company_id = ? AND e.status IN ('POSTED', 'REVERSED') AND e.voucher_date <= ?
             GROUP BY l.account_id", [$this->company->id(), $asOf]))->pluck('balance', 'account_id');
    }

    /** An ordinary ledger of the same class under the group, at any depth, else under the group's nearest ancestor. */
    private function nearestLedger(object $group): ?object
    {
        $accounts = $this->accounts()->orderBy('code')->get()->keyBy('id');
        $children = $accounts->groupBy(fn ($a) => $a->parent_id ?? 0);
        $under = function (object $node) use (&$under, $children) {
            return collect($children[$node->id] ?? [])->flatMap(fn ($a) => $a->is_group ? $under($a) : [$a]);
        };

        for ($node = $group; $node !== null; $node = $accounts[$node->parent_id] ?? null) {
            $found = $under($node)->filter(fn ($a) => ! $a->is_control && $a->class === $group->class && ! in_array($a->sub_type, ['ROUNDING', 'FUND_BALANCE'], true));
            if ($found->isNotEmpty()) {
                return $found->firstWhere('allow_manual', true) ?? $found->first();
            }
        }

        return null;
    }

    private function assertFree(string $column, string $value): void
    {
        if ($this->accounts()->where($column, $value)->exists()) {
            throw new InvalidArgumentException(__('Another account already uses ":value".', ['value' => $value]));
        }
    }

    private function assertUnused(object $account): void
    {
        if ($this->accounts()->where('parent_id', $account->id)->where('is_active', true)->exists()) {
            throw new InvalidArgumentException(__('Switch off the accounts under :code first.', ['code' => $account->code]));
        }
        if (! Money::of($this->balances('9999-12-31')[$account->id] ?? '0')->isZero()) {
            throw new InvalidArgumentException(__('Account :code has a balance.', ['code' => $account->code]));
        }
        if ($this->db->table('fund')->where('balance_account_id', $account->id)->where('is_active', true)->exists()) {
            throw new InvalidArgumentException(__('Account :code holds the balance of a fund.', ['code' => $account->code]));
        }
    }

    private function change(callable $callback): void
    {
        $this->db->transaction(function () use ($callback) {
            (new HashChain($this->db))->lockHead((int) $this->company->id());
            $callback();
        });
    }

    private function audit(int $id, string $action, string $actor, ?array $before, array $after): void
    {
        (new AuditLog($this->db))->record((int) $this->company->id(), 'account', $id, $action, $actor, $before, $after);
    }
}
