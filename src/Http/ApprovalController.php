<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\Budgets;
use SuperAdmin\Admin\Hisab\Entries;
use SuperAdmin\Admin\Hisab\MonthClose;
use SuperAdmin\Admin\Hisab\Payroll;
use SuperAdmin\Admin\Hisab\Screens;

/** What the second person does. All of it is under hisab/approvals, so one permission covers it. */
class ApprovalController extends Controller
{
    public function index(Payroll $payroll)
    {
        $db = $this->books->db;

        return Screens::page(__('Approvals'), 'approvals', [
            'entries' => EntryController::query($this->books)->where('e.status', 'SUBMITTED')->orderBy('e.entry_date')->orderBy('e.id')->limit(200)->get(),
            'runs' => $this->books->table('payroll_run as r')->where('r.status', 'SUBMITTED')
                ->select(['r.*'])->selectSub($db->table('payroll_line')->selectRaw('SUM(net)')->whereColumn('run_id', 'r.id'), 'total')->orderBy('r.id')->get(),
            'vouchers' => $this->books->table('journal_entry')->where('status', 'SUBMITTED')->count(),
            'budgets' => $this->books->table('budget as b')->join($db->name('fiscal_year as y'), 'y.id', '=', 'b.fiscal_year_id')->where('b.status', 'DRAFT')->get(['y.id', 'y.code', 'b.prepared_by']),
            'actor' => Screens::actor(), 'self' => (bool) $this->books->setting('self_approval'), 'kinds' => array_map(fn ($k) => __($k), Entries::KINDS),
        ]);
    }

    public function entry(Request $request, Entries $entries, int $id, string $action)
    {
        $text = $this->text($request, $action);

        return $this->attempt(fn () => match ($action) {
            'approve' => $entries->approve($id, Screens::actor()),
            'return' => $entries->giveBack($id, $text, Screens::actor()),
            'cancel' => $entries->cancel($id, $text, Screens::actor()),
        }, fn () => $request->boolean('list') ? [route('hisab.approvals'), $this->said($action)] : [route('hisab.entries.show', $id), $this->said($action)]);
    }

    public function payroll(Request $request, Payroll $payroll, int $id, string $action)
    {
        $text = $this->text($request, $action);

        return $this->attempt(fn () => match ($action) {
            'approve' => $payroll->approve($id, Screens::actor()),
            'return' => $payroll->giveBack($id, $text, Screens::actor()),
            'cancel' => $payroll->cancel($id, $text, Screens::actor()),
        }, fn () => [route('hisab.payroll.show', $id), $this->said($action)]);
    }

    public function budget(Budgets $budgets, int $year)
    {
        return $this->attempt(fn () => $budgets->approve($year, Screens::actor()), fn () => [route('hisab.budget', ['year' => $year]), __('Budget approved.')]);
    }

    public function close(Request $request, MonthClose $close, string $month, string $action)
    {
        $text = $request->validate(['text' => [$action === 'reopen' ? 'required' : 'nullable', 'string', 'max:300']])['text'] ?? null;
        $actor = Screens::actor();

        return $this->attempt(fn () => match ($action) {
            'approve' => $close->step($month, 'approved', ['note' => $text], $actor),
            'lock' => $close->lock($month, 'LOCKED', $actor),
            'reopen' => $close->reopen($month, $text, $actor),
            'publish' => $close->publish($month, $actor),
            'withdraw' => $close->withdraw($month, $actor),
        }, fn () => [route('hisab.close', ['month' => $month]), ['approve' => __('Month approved.'), 'lock' => __('Month locked.'), 'reopen' => __('Month opened again.'),
            'publish' => __('Statement published.'), 'withdraw' => __('Statement withdrawn.')][$action]]);
    }

    private function text(Request $request, string $action): string
    {
        return (string) ($request->validate(['text' => [$action === 'approve' ? 'nullable' : 'required', 'string', 'max:300']], [], ['text' => __('reason')])['text'] ?? '');
    }

    private function said(string $action): string
    {
        return ['approve' => __('Approved.'), 'return' => __('Sent back.'), 'cancel' => __('Cancelled.')][$action];
    }
}
