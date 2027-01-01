<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\Payroll;
use SuperAdmin\Admin\Hisab\Screens;

class PayrollController extends Controller
{
    public function index()
    {
        $runs = $this->books->table('payroll_run as r')->select(['r.*'])
            ->selectSub($this->books->db->table('payroll_line')->selectRaw('SUM(net)')->whereColumn('run_id', 'r.id'), 'total')
            ->orderByDesc('r.month')->orderByDesc('r.run_no')->paginate(50);

        return Screens::page(__('Payroll'), 'payroll', ['runs' => $runs, 'money' => $this->books->moneyAccounts(), 'funds' => $this->funds()]);
    }

    public function store(Request $request, Payroll $payroll)
    {
        $data = $request->validate(['month' => ['required', 'string', 'max:7'], 'money_account_id' => ['nullable', 'integer'], 'fund_id' => ['nullable', 'integer']]);
        // A number that is not one of this company's counts as not chosen.
        $pick = fn (string $field, $options) => $options->has($data[$field] ?? '') ? (int) $data[$field] : null;

        return $this->attempt(
            fn () => $payroll->create($data['month'], $pick('money_account_id', $this->books->moneyAccounts()), $pick('fund_id', $this->funds()), Screens::actor()),
            fn (int $id) => [route('hisab.payroll.show', $id), __('Salary run made. Check the amounts.')]);
    }

    public function show(Request $request, Payroll $payroll, int $id)
    {
        $run = $this->books->find('payroll_run', $id);
        $data = ['run' => $run] + $payroll->sheet($id);
        $title = __('Salaries of :month', ['month' => $run->month]).($run->run_no > 1 ? ' ('.$run->run_no.')' : '');
        if ($request->boolean('print')) {
            return Screens::print($title, 'payroll-sheet', $data + ['edit' => false, 'print' => true], ['landscape' => count($data['components']) > 4]);
        }

        return Screens::page($title, 'payroll-run', $data + [
            'money' => $this->books->moneyAccounts(), 'mayApprove' => $run->prepared_by !== Screens::actor() || $this->books->setting('self_approval'),
            'others' => $run->status !== 'DRAFT' ? collect() : $payroll->staff($run->month)->whereNotIn('party_id', $data['lines']->pluck('party_id'))->pluck('name', 'party_id'),
        ]);
    }

    public function update(Request $request, Payroll $payroll, int $id)
    {
        $data = $request->validate(['amounts' => ['nullable', 'array'], 'amounts.*' => ['array'], 'amounts.*.*' => ['nullable', 'string', 'max:30'], 'remove' => ['nullable', 'array'], 'remove.*' => ['integer'], 'add' => ['nullable', 'integer']]);

        return $this->attempt(
            fn () => $payroll->save($id, $data['amounts'] ?? [], $data['remove'] ?? [], isset($data['add']) ? (int) $data['add'] : null),
            fn () => [route('hisab.payroll.show', $id), __('Saved.')]);
    }

    public function act(Request $request, Payroll $payroll, int $id, string $action)
    {
        $data = $action !== 'pay' ? [] : $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'money_account_id' => ['required', 'integer'], 'instrument_no' => ['nullable', 'string', 'max:30']]);

        return $this->attempt(function () use ($payroll, $id, $action, $data) {
            $actor = Screens::actor();
            switch ($action) {
                case 'submit':
                    $payroll->submit($id, $actor);
                    break;
                case 'book':
                    $payroll->accrue($id, $actor);
                    break;
                case 'pay':
                    $payroll->payOut($id, $data['date'], (int) $data['money_account_id'], $data['instrument_no'] ?? null, $actor);
                    break;
                default:
                    // Here only what nobody has approved. The rest needs the right to approve.
                    abort_unless($this->books->find('payroll_run', $id)->status === 'DRAFT', 403);
                    $payroll->cancel($id, __('Cancelled by its maker.'), $actor);
            }
        }, fn () => [route('hisab.payroll.show', $id), ['submit' => __('Sent for approval.'), 'book' => __('Salaries booked.'), 'pay' => __('Salaries paid.'), 'discard' => __('Cancelled.')][$action]]);
    }

    private function funds()
    {
        return $this->books->company()->fund_accounting ? $this->books->funds() : collect();
    }
}
