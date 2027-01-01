<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\HisabServiceProvider;
use SuperAdmin\Admin\Hisab\Screens;

class YearController extends Controller
{
    public function __construct(private CurrentCompany $company, private Ledger $ledger) {}

    public function index()
    {
        $db = HisabServiceProvider::db();
        $years = $db->table('fiscal_year')->where('company_id', $this->company->id())->orderByDesc('start_date')->get();
        $periods = $db->table('fiscal_period')->whereIn('fiscal_year_id', $years->pluck('id'))->orderBy('period_no')->get()->groupBy('fiscal_year_id');

        return Screens::page(__('Fiscal years'), 'years', ['years' => $years, 'periods' => $periods]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9\-]+$/'],
            'start_date' => ['required', 'date_format:Y-m-d', 'regex:/-01$/'],
        ], ['start_date.regex' => __('A fiscal year starts on the first day of a month.')]);
        $taken = HisabServiceProvider::db()->table('fiscal_year')->where('company_id', $this->company->id())->where('code', $data['code'])->exists();
        if ($taken) {
            return back()->withInput()->withErrors(__('Fiscal year :code exists already.', ['code' => $data['code']]));
        }
        try {
            $this->ledger->openFiscalYear((int) $this->company->id(), $data['code'], $data['start_date'], Screens::actor());
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors($e->getMessage());
        }

        return redirect()->route('hisab.years')->with('hisab', __('Fiscal year :code opened.', ['code' => $data['code']]));
    }

    public function lock(Request $request, string $code, int $no)
    {
        $level = $request->validate(['level' => ['required', Rule::in(['OPEN', 'SOFT_LOCK', 'LOCKED'])]])['level'];
        try {
            $level === 'OPEN'
                ? $this->ledger->unlockPeriod((int) $this->company->id(), $code, $no, Screens::actor())
                : $this->ledger->lockPeriod((int) $this->company->id(), $code, $no, $level, Screens::actor());
        } catch (LedgerException $e) {
            return back()->withErrors($e->getMessage());
        }

        return redirect()->route('hisab.years')->with('hisab', __('Period saved.'));
    }
}
