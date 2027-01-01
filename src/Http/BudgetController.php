<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use OpenHisab\Support\Money;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\Budgets;
use SuperAdmin\Admin\Hisab\Screens;

class BudgetController extends Controller
{
    public function index(Request $request, Budgets $budgets)
    {
        $request->validate(['year' => ['nullable', 'integer'], 'account' => ['nullable', 'integer']]);
        $years = $this->books->table('fiscal_year')->orderByDesc('start_date')->get(['id', 'code', 'start_date']);
        $year = $years->firstWhere('id', $request->input('year') ?? $this->books->year()->id ?? null) ?? abort(404);
        $budget = $budgets->of((int) $year->id);
        $lines = $budget === null ? [] : $budgets->lines((int) $budget->id);
        $ledgers = $this->books->ledgers(['INCOME', 'EXPENSE']);
        $account = $ledgers->has($request->input('account') ?? '') ? (int) $request->input('account') : null;

        return Screens::page(__('Budget'), 'budget', [
            'years' => $years->pluck('code', 'id'), 'year' => $year, 'budget' => $budget, 'ledgers' => $ledgers, 'account' => $account, 'amounts' => $lines[$account] ?? [],
            'totals' => collect($lines)->map(fn ($l) => Money::out(Books::sum($l))),
            'months' => collect(range(1, 12))->mapWithKeys(fn ($n) => [$n => \Illuminate\Support\Carbon::parse($year->start_date)->addMonthsNoOverflow($n - 1)->format('Y-m')]),
            'mayApprove' => $budget !== null && ($budget->prepared_by !== Screens::actor() || $this->books->setting('self_approval')),
        ]);
    }

    public function store(Request $request, Budgets $budgets)
    {
        $data = $request->validate(['year' => ['required', 'integer'], 'account' => ['required', 'integer'], 'amounts' => ['required', 'array', 'max:13'], 'amounts.*' => ['nullable', 'string', 'max:30']]);

        return $this->attempt(fn () => $budgets->save((int) $data['year'], (int) $data['account'], $data['amounts'], Screens::actor()),
            fn () => [route('hisab.budget', ['year' => $data['year']]), __('Saved.')]);
    }
}
