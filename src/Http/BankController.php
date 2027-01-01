<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\Reconciliations;
use SuperAdmin\Admin\Hisab\Screens;

class BankController extends Controller
{
    private const BALANCE = ['required', 'string', 'max:30'];

    public function index()
    {
        $list = $this->books->table('bank_reconciliation as r')->join($this->books->db->name('account as a'), 'a.id', '=', 'r.account_id')
            ->orderByDesc('r.statement_date')->orderByDesc('r.id')->select(['r.*', 'a.code', 'a.name'])->paginate(50);

        return Screens::page(__('Bank reconciliation'), 'bank', ['list' => $list, 'accounts' => $this->books->moneyAccounts('BANK')]);
    }

    public function store(Request $request, Reconciliations $bank)
    {
        $data = $request->validate(['account_id' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d'], 'balance' => self::BALANCE]);

        return $this->attempt(fn () => $bank->open((int) $data['account_id'], $data['date'], $data['balance'], Screens::actor()),
            fn (int $id) => [route('hisab.bank.show', $id), __('Tick the lines that the bank statement shows.')]);
    }

    public function show(Request $request, Reconciliations $bank, int $id)
    {
        $r = $this->books->find('bank_reconciliation', $id);
        $lines = $bank->lines($r);
        $data = ['r' => $r, 'lines' => $lines, 's' => $bank->statement($r, $lines), 'account' => $this->books->find('account', $r->account_id)];

        return $request->boolean('print')
            ? Screens::print(__('Bank reconciliation'), 'bank-statement', $data)
            : Screens::page(__('Bank reconciliation'), 'bank-show', $data);
    }

    public function update(Request $request, Reconciliations $bank, int $id)
    {
        $data = $request->validate(['balance' => self::BALANCE, 'lines' => ['nullable', 'array'], 'lines.*' => ['integer']]);

        return $this->attempt(function () use ($request, $bank, $id, $data) {
            $bank->save($id, $data['lines'] ?? [], $data['balance']);
            if ($request->boolean('finish')) {
                $bank->finish($id, Screens::actor());
            }
        }, fn () => [route('hisab.bank.show', $id), $request->boolean('finish') ? __('Reconciliation finished.') : __('Saved.')]);
    }

    public function discard(Reconciliations $bank, int $id)
    {
        return $this->attempt(fn () => $bank->discard($id, Screens::actor()), fn () => [route('hisab.bank'), __('Reconciliation deleted.')]);
    }
}
