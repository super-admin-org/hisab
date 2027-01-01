<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Ledger;
use OpenHisab\LedgerException;
use OpenHisab\Support\Money;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\Chart;
use SuperAdmin\Admin\Hisab\CurrentCompany;
use SuperAdmin\Admin\Hisab\HisabServiceProvider;
use SuperAdmin\Admin\Hisab\Screens;

/**
 * Vouchers: one user enters and submits, another approves, and approval posts. The core enforces the second person.
 */
class VoucherController extends Controller
{
    /** Made by the core itself (reversals) or by a year-end process (closing). */
    private const NOT_MANUAL = ['REVERSAL', 'CLOSING'];

    public function __construct(
        private CurrentCompany $company,
        private Ledger $ledger,
        private Chart $chart,
    ) {}

    public function index(Request $request)
    {
        $status = $request->input('status');
        $vouchers = $this->query()->when(is_string($status) && $status !== '', fn ($q) => $q->where('e.status', $status))
            ->orderByDesc('e.id')->paginate(50)->withQueryString();

        return Screens::page(__('Vouchers'), 'vouchers', ['vouchers' => $vouchers, 'status' => $status]);
    }

    public function create(Request $request)
    {
        $list = fn (string $table) => $this->table($table)->where('is_active', true)->orderBy('code')->get(['code', 'name'])
            ->mapWithKeys(fn ($r) => [$r->code => $r->code.' '.$r->name]);

        return Screens::page(__('New voucher'), 'voucher-form', [
            'types' => $this->table('voucher_type')->whereNotIn('nature', self::NOT_MANUAL)->orderBy('id')->pluck('name', 'code'),
            'ledgers' => $this->chart->ledgers(manualOnly: true),
            // Columns appear only when the company uses them.
            'dimensions' => array_filter([
                'party' => $list('party'), 'cost_centre' => $list('cost_centre'), 'fund' => $list('fund'),
            ], fn ($options) => $options->isNotEmpty()),
            'count' => max(min((int) $request->input('lines', 8), 100), count((array) old('lines', []))),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', 'string'],
            'date' => ['required', 'date_format:Y-m-d'],
            'narration' => ['required', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:60'],
            'lines' => ['required', 'array', 'max:100'],
            'lines.*.account' => ['nullable', 'string'],
            'lines.*.debit' => ['nullable', 'string', 'regex:/^[0-9][0-9,]{0,14}(\.[0-9]{1,4})?$/'],
            'lines.*.credit' => ['nullable', 'string', 'regex:/^[0-9][0-9,]{0,14}(\.[0-9]{1,4})?$/'],
            'lines.*.party' => ['nullable', 'string'],
            'lines.*.cost_centre' => ['nullable', 'string'],
            'lines.*.fund' => ['nullable', 'string'],
            'lines.*.narration' => ['nullable', 'string', 'max:300'],
        ], [], ['lines.*.debit' => __('debit'), 'lines.*.credit' => __('credit')]);

        $nature = $this->table('voucher_type')->where('code', $data['type'])->value('nature');
        if ($nature === null || in_array($nature, self::NOT_MANUAL, true)) {
            throw ValidationException::withMessages(['type' => __('Choose a voucher type.')]);
        }

        $lines = [];
        foreach ($data['lines'] as $l) {
            $amounts = array_map(fn ($v) => $v === null || Money::of($v)->isZero() ? null : $v, [$l['debit'] ?? null, $l['credit'] ?? null]);
            if (blank($l['account'] ?? null) && $amounts === [null, null]) {
                continue;
            }
            $lines[] = new VoucherLine((string) ($l['account'] ?? ''), $amounts[0], $amounts[1], party: $l['party'] ?? null,
                costCentre: $l['cost_centre'] ?? null, fund: $l['fund'] ?? null, narration: $l['narration'] ?? null);
        }

        $actor = Screens::actor();
        try {
            $id = HisabServiceProvider::db()->transaction(function () use ($data, $lines, $actor) {
                $id = $this->ledger->createDraft(new VoucherDraft((int) $this->company->id(), $data['type'], $data['date'],
                    $data['narration'], $lines, $data['reference'] ?? null), $actor);
                $this->ledger->submit($id, $actor);

                return $id;
            });
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(Books::explain($e));
        }

        return redirect()->route('hisab.vouchers.show', $id)->with('hisab', __('Voucher submitted for approval.'));
    }

    public function show(int $id)
    {
        $voucher = $this->find($id);
        $db = HisabServiceProvider::db();
        $lines = $db->table('journal_line as l')->join($db->name('account as a'), 'a.id', '=', 'l.account_id')
            ->leftJoin($db->name('party as p'), 'p.id', '=', 'l.party_id')->leftJoin($db->name('cost_centre as c'), 'c.id', '=', 'l.cost_centre_id')
            ->leftJoin($db->name('fund as f'), 'f.id', '=', 'l.fund_id')->where('l.entry_id', $id)->orderBy('l.line_no')
            ->get(['a.code', 'a.name', 'p.name as party', 'c.name as cost_centre', 'f.name as fund', 'l.debit', 'l.credit', 'l.line_narration']);

        return Screens::page($voucher->voucher_no ?? __('Voucher'), 'voucher', [
            'voucher' => $voucher, 'lines' => $lines, 'source' => $this->source($id),
            'mayApprove' => ! $voucher->requires_approval || $voucher->created_by !== Screens::actor(),
        ]);
    }

    public function act(Request $request, int $id, string $action)
    {
        $this->find($id);
        $actor = Screens::actor();
        if ($action === 'reverse') {
            $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:300']]);
            if ($this->source($id) !== null) {
                return back()->withErrors(__('This voucher was made on another page. Cancel it there, so that both stay the same.'));
            }
        }
        try {
            $message = HisabServiceProvider::db()->transaction(function () use ($request, &$id, $action, $actor) {
                switch ($action) {
                    case 'approve':
                        $this->ledger->approve($id, $actor);

                        return __('Voucher :number posted.', ['number' => $this->ledger->post($id, $actor)->number]);
                    case 'cancel':
                        $this->ledger->cancelDraft($id, $actor);

                        return __('Voucher cancelled.');
                    default:
                        $id = $this->ledger->reverse($id, $request->input('date'), $request->input('reason'), $actor);

                        return __('Reversal submitted for approval.');
                }
            });
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(Books::explain($e));
        }

        return redirect()->route('hisab.vouchers.show', $id)->with('hisab', $message);
    }

    /** The page that made this voucher and can undo it: [route, id], or null for a voucher of its own. */
    private function source(int $id): ?array
    {
        $entry = $this->table('entry')->where('journal_entry_id', $id)->value('id');
        $run = $entry !== null ? null : $this->table('payroll_run')->where(fn ($q) => $q->where('accrual_entry_id', $id)->orWhere('payment_entry_id', $id))->value('id');

        $due = $entry !== null || $run !== null ? null : $this->table('demand_voucher as v')->join(HisabServiceProvider::db()->name('charge_demand as d'), 'd.id', '=', 'v.demand_id')
            ->where('v.journal_entry_id', $id)->value('d.party_id');

        return $entry !== null ? ['hisab.entries.show', $entry] : ($run !== null ? ['hisab.payroll.show', $run] : ($due !== null ? ['hisab.dues', ['party' => $due, 'status' => 'ALL']] : null));
    }

    private function table(string $name)
    {
        return HisabServiceProvider::db()->table($name)->where((preg_match('/ as (\w+)$/', $name, $m) ? $m[1].'.' : '').'company_id', $this->company->id());
    }

    private function query()
    {
        $db = HisabServiceProvider::db();

        return $db->table('journal_entry as e')->join($db->name('voucher_type as t'), 't.id', '=', 'e.voucher_type_id')
            ->where('e.company_id', $this->company->id())
            ->select(['e.*', 't.name as type', 't.requires_approval'])
            ->selectSub($db->table('journal_line')->selectRaw('SUM(debit)')->whereColumn('entry_id', 'e.id'), 'total');
    }

    private function find(int $id): object
    {
        return $this->query()->where('e.id', $id)->first() ?? abort(404);
    }
}
