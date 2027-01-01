<?php

namespace SuperAdmin\Admin\Hisab\Http;

use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use OpenHisab\Support\Money;
use SuperAdmin\Admin\Hisab\Billing;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\MonthClose;
use SuperAdmin\Admin\Hisab\Screens;

class OverviewController extends Controller
{
    public function index(Ledger $ledger, MonthClose $close)
    {
        $b = $this->books;
        $today = now()->toDateString();
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->startOfMonth()->subMonths($i);
            try {
                $totals = $ledger->receiptsAndPayments($b->id(), $month->toDateString(), $month->copy()->endOfMonth()->toDateString())['totals'];
            } catch (LedgerException $e) {
                continue; // before the first fiscal year
            }
            $months[$month->format('Y-m')] = ['receipts' => $totals['receipts'], 'payments' => $totals['payments'],
                'net' => Money::out(Money::of($totals['receipts'])->minus(Money::of($totals['payments'])))];
        }
        $waiting = fn (string $table, string $status) => $b->table($table)->where('status', $status)->count();

        return Screens::page(__('Overview'), 'overview', [
            'money' => $b->moneyAccounts()->map(fn ($name, $id) => ['name' => $name, 'code' => $code = $b->code('account', $id), 'balance' => $b->balance($code, $today)]),
            'funds' => $b->company()->fund_accounting ? $ledger->fundBalances($b->id(), $today) : [],
            'months' => $months,
            'waiting' => [
                ['label' => __('Entries that wait for approval'), 'count' => $waiting('entry', 'SUBMITTED'), 'url' => route('hisab.approvals')],
                ['label' => __('Entries sent back'), 'count' => $waiting('entry', 'RETURNED'), 'url' => route('hisab.entries', ['status' => 'RETURNED'])],
                ['label' => __('Vouchers that wait for approval'), 'count' => $waiting('journal_entry', 'SUBMITTED'), 'url' => route('hisab.vouchers', ['status' => 'SUBMITTED'])],
                ['label' => __('Salary runs that wait for approval'), 'count' => $waiting('payroll_run', 'SUBMITTED'), 'url' => route('hisab.approvals')],
            ],
            'due' => Money::out(Books::sum($b->table('charge_demand')->whereIn('status', ['OPEN', 'PARTIAL'])->where('due_date', '<=', $today)->get()->map(fn ($d) => Billing::due($d)))),
            'close' => $close->next(),
            'started' => $b->table('entry_template')->exists(),
        ]);
    }
}
