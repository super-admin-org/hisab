<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use InvalidArgumentException;
use OpenHisab\LedgerException;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\Chart;
use SuperAdmin\Admin\Hisab\Reports;
use SuperAdmin\Admin\Hisab\Screens;
use SuperAdmin\Admin\Hisab\Spreadsheet;

class ReportController extends Controller
{
    public function show(Request $request, Reports $reports, Chart $chart, string $report)
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'account' => ['nullable', 'string', 'max:20'], 'party' => ['nullable', 'integer'],
        ]);
        $chooses = array_slice(Reports::ALL[$report], 1);
        $year = $this->books->year();
        $month = in_array($report, ['monthly', 'audit', 'receipts'], true);
        $from = $request->input('from') ?? ($month ? now()->startOfMonth()->toDateString() : $year->start_date ?? now()->startOfYear()->toDateString());
        $to = $request->input('to') ?? ($report === 'dues' ? now()->toDateString() : ($month ? now()->endOfMonth()->toDateString() : $year->end_date ?? now()->toDateString()));
        $ledgers = in_array('account', $chooses, true) ? $chart->ledgers() : collect();
        $parties = in_array('party', $chooses, true) ? $this->books->parties() : collect();
        // PHP turns numeric array keys into integers.
        $account = (string) ($request->input('account') ?? $ledgers->keys()->first());
        $party = (string) ($request->input('party') ?? $parties->keys()->first());

        $table = $error = null;
        try {
            $table = $reports->make($report, ['to' => $to, 'account' => $account, 'party' => $party] + (in_array('date', $chooses, true) ? [] : ['from' => $from]));
        } catch (LedgerException|InvalidArgumentException $e) {
            $error = Books::explain($e);
        }
        $title = __(Reports::ALL[$report][0]);
        $about = implode(' · ', array_filter([$ledgers[$account] ?? null, $parties[$party] ?? null, in_array('date', $chooses, true) ? $to : $from.' – '.$to]));

        if ($table !== null && $request->query('export') === 'csv') {
            return response(Reports::csv($table), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$report.'-'.$to.'.csv"']);
        }
        if ($table !== null && $request->query('export') === 'xlsx') {
            return self::excel(array_merge([$title, $about], [$table]), $title, $report.'-'.$to);
        }
        if ($table !== null && ($request->boolean('print') || $request->boolean('pdf'))) {
            return Screens::print($title, 'table', ['table' => $table, 'about' => $about, 'links' => null], ['landscape' => count($table['columns']) > 7]);
        }

        return Screens::page($title, 'report', [
            'report' => $report, 'chooses' => $chooses, 'from' => $from, 'to' => $to, 'account' => $account, 'party' => $party, 'ledgers' => $ledgers, 'parties' => $parties,
            'table' => $table, 'error' => $error,
        ]);
    }

    public static function excel(array $parts, string $title, string $file)
    {
        return response(Spreadsheet::make($parts, $title), 200,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$file.'.xlsx"']);
    }
}
