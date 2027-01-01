<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\Billing;
use SuperAdmin\Admin\Hisab\Screens;

class DueController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['status' => ['nullable', 'string', 'max:10'], 'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'], 'party' => ['nullable', 'integer']]);
        $db = $this->books->db;
        $status = $f['status'] ?? 'DUE';
        $dues = $this->books->table('charge_demand as d')->join($db->name('party as p'), 'p.id', '=', 'd.party_id')->join($db->name('charge_head as h'), 'h.id', '=', 'd.head_id')
            ->when($status === 'DUE', fn ($q) => $q->whereIn('d.status', ['OPEN', 'PARTIAL']), fn ($q) => $q->when($status !== 'ALL', fn ($q) => $q->where('d.status', $status)))
            ->when($f['month'] ?? null, fn ($q, $v) => $q->where('d.month', $v))->when($f['party'] ?? null, fn ($q, $v) => $q->where('d.party_id', $v))
            ->orderByDesc('d.month')->orderBy('p.code')->orderBy('d.id')->select(['d.*', 'p.code', 'p.name', 'h.name as head', 'h.template_id'])->paginate(100)->withQueryString();

        return Screens::page(__('Dues'), 'dues', ['booked' => app(Billing::class)->booked($dues->pluck('id')->all()), 'dues' => $dues, 'status' => $status, 'filter' => $f, 'parties' => $this->books->parties(), 'plans' => $this->books->table('charge_plan')->exists()]);
    }

    public function run(Request $request, Billing $billing)
    {
        $month = $request->validate(['month' => ['required', 'string', 'max:7']])['month'];

        return $this->attempt(fn () => $billing->run($month, Screens::actor()), fn (int $made) => [route('hisab.dues'), __(':count new dues made.', ['count' => $made])]);
    }

    public function act(Request $request, Billing $billing, int $id, string $action)
    {
        $data = $action === 'cancel' ? [] : $request->validate(['amount' => ['required', 'string', 'max:30'], 'reason' => ['required', 'string', 'max:200']]);

        return $this->attempt(
            fn () => $action === 'waive' ? $billing->waive($id, $data['amount'], $data['reason'], Screens::actor()) : $billing->cancel($id, Screens::actor()),
            fn () => [url()->previous(route('hisab.dues')), $action === 'waive' ? __('Waived.') : __('Cancelled.')]);
    }
}
