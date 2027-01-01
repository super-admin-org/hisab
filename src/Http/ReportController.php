<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use OpenHisab\Support\Money;
use SuperAdmin\Admin\Hisab\Chart;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\HisabServiceProvider;
use SuperAdmin\Admin\Hisab\Screens;

class ReportController extends Controller
{
    public const REPORTS = [
        'trial-balance' => 'Trial balance',
        'ledger' => 'Ledger',
        'day-book' => 'Day book',
        'receipts-payments' => 'Receipts and payments',
    ];

    public function __construct(
        private CurrentCompany $company,
        private Ledger $ledger,
        private Chart $chart,
    ) {}

    public function show(Request $request, string $report)
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'account' => ['nullable', 'string', 'max:20'],
        ]);
        $id = (int) $this->company->id();
        $year = $this->year($id);
        $from = $request->input('from') ?? $year?->start_date ?? now()->startOfYear()->toDateString();
        $to = $request->input('to') ?? $year?->end_date ?? now()->toDateString();
        $ledgers = $report === 'ledger' ? $this->chart->ledgers() : collect();
        $account = $request->input('account') ?? $ledgers->keys()->first();
        // PHP turns numeric array keys into integers.
        $account = $account === null ? null : (string) $account;

        $data = $error = null;
        try {
            $data = match ($report) {
                'trial-balance' => $this->ledger->trialBalance($id, $from, $to),
                'ledger' => $account === null ? null : $this->ledger->ledger($id, $account, $from, $to),
                'day-book' => $this->ledger->dayBook($id, $from, $to),
                'receipts-payments' => $this->ledger->receiptsAndPayments($id, $from, $to),
            };
        } catch (LedgerException $e) {
            $error = $e->getMessage();
        }

        return Screens::page(__(self::REPORTS[$report]), 'report', [
            'report' => $report, 'from' => $from, 'to' => $to, 'account' => $account, 'ledgers' => $ledgers, 'data' => $data, 'error' => $error,
            'sum' => fn (array $rows, string $column) => Money::out(array_reduce($rows, fn ($s, $r) => $s->plus(Money::of($r[$column])), BigDecimal::zero())),
        ]);
    }

    /** The fiscal year of today, else the latest one. */
    private function year(int $id): ?object
    {
        return HisabServiceProvider::db()->selectOne(
            'SELECT start_date, end_date FROM acc.fiscal_year WHERE company_id = ? ORDER BY CASE WHEN ? BETWEEN start_date AND end_date THEN 0 ELSE 1 END, start_date DESC LIMIT 1',
            [$id, now()->toDateString()]);
    }
}
