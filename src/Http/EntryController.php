<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use SuperAdmin\Admin\Hisab\CustomFields;
use SuperAdmin\Admin\Hisab\Entries;
use SuperAdmin\Admin\Hisab\Qr;
use SuperAdmin\Admin\Hisab\Screens;

class EntryController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', 'string', 'max:10'],
            'head' => ['nullable', 'integer'], 'party' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:60'],
        ]);
        $entries = self::query($this->books)
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('e.entry_date', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('e.entry_date', '<=', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('e.status', $v))->when($f['head'] ?? null, fn ($q, $v) => $q->where('e.template_id', $v))
            ->when($f['party'] ?? null, fn ($q, $v) => $q->where('e.party_id', $v))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.$v.'%';
                $q->where(fn ($q) => $q->where('e.narration', 'like', $like)->orWhere('e.voucher_no', 'like', $like)->orWhere('e.reference', 'like', $like)->orWhere('r.receipt_no', 'like', $like));
            })
            ->orderByDesc('e.entry_date')->orderByDesc('e.id')->paginate(50)->withQueryString();

        return Screens::page(__('Entries'), 'entries', [
            'entries' => $entries, 'filter' => $f, 'kinds' => $this->kinds(), 'parties' => $this->books->parties(),
            'heads' => $this->books->table('entry_template')->orderBy('sort')->orderBy('code')->pluck('name', 'id'),
        ]);
    }

    public function create(Request $request)
    {
        $request->validate(['replaces' => ['nullable', 'integer'], 'head' => ['nullable', 'integer'], 'party' => ['nullable', 'integer']]);
        $old = null;
        if ($request->filled('replaces')) {
            $old = $this->books->find('entry', $request->input('replaces'));
            abort_if($old->status !== 'REVERSED', 404);
        }

        return $this->form($request, $old, null);
    }

    public function edit(Request $request, int $id)
    {
        $entry = $this->books->find('entry', $id);
        abort_unless(in_array($entry->status, ['SUBMITTED', 'RETURNED'], true), 404);

        return $this->form($request, $entry, $id);
    }

    public function store(Request $request, Entries $entries)
    {
        return $this->save($request, $entries, null);
    }

    public function update(Request $request, Entries $entries, int $id)
    {
        return $this->save($request, $entries, $id);
    }

    public function show(int $id)
    {
        $entry = self::query($this->books)->where('e.id', $id)->first() ?? abort(404);
        $name = fn (string $table, $id) => $id === null ? null : $this->books->table($table)->where('id', $id)->value('name');

        return Screens::page($entry->voucher_no ?? __('Entry'), 'entry', [
            'e' => $entry, 'files' => $this->books->table('attachment')->where('entry_id', $id)->get(['id', 'name', 'size']),
            'custom' => app(CustomFields::class)->show('ENTRY', $entry->custom_values), 'warnings' => $entry->warnings === null ? [] : json_decode($entry->warnings, true),
            'names' => array_filter([
                __('Cash or bank account') => $name('account', $entry->money_account_id), __('Into account') => $name('account', $entry->to_money_account_id),
                __('Fund') => $name('fund', $entry->fund_id), __('Into fund') => $name('fund', $entry->to_fund_id), __('Cost centre') => $name('cost_centre', $entry->cost_centre_id),
            ]),
            'replacedBy' => $this->books->table('entry')->where('replaces_id', $id)->value('id'),
            'mayApprove' => $entry->created_by !== Screens::actor() || $this->books->setting('self_approval'),
            'kinds' => $this->kinds(),
        ]);
    }

    public function discard(Entries $entries, int $id)
    {
        return $this->attempt(fn () => $entries->discard($id, Screens::actor()), fn () => [route('hisab.entries'), __('Entry cancelled.')]);
    }

    public function file(int $id, int $file)
    {
        $file = $this->books->table('attachment')->where('entry_id', $id)->where('id', $file)->first() ?? abort(404);
        abort_unless(Entries::disk()->exists($file->path), 404);

        // Never shown as a page of this site, whatever the file says about itself.
        return Entries::disk()->download($file->path, str_replace(['/', '\\', '%'], '-', $file->name), ['X-Content-Type-Options' => 'nosniff']);
    }

    public function receipt(int $id)
    {
        $receipt = $this->books->find('receipt', $id);

        return Screens::print(__('Receipt').' '.$receipt->receipt_no, 'receipt', [
            'r' => $receipt, 'entry' => self::query($this->books)->where('e.id', $receipt->entry_id)->first(),
            'check' => $check = config('hisab.public.enabled') ? route('hisab.public.receipt', [$this->books->id(), $receipt->verify_key]) : null,
            'qr' => $check === null ? null : Qr::image($check),
        ]);
    }

    /** Entries with the names a list shows. */
    public static function query($books)
    {
        $db = $books->db;

        return $books->table('entry as e')->leftJoin($db->name('entry_template as t'), 't.id', '=', 'e.template_id')
            ->leftJoin($db->name('party as p'), 'p.id', '=', 'e.party_id')->leftJoin($db->name('receipt as r'), 'r.entry_id', '=', 'e.id')
            ->select(['e.*', 't.name as head', 'p.name as party', 'r.id as receipt_id', 'r.receipt_no', 'r.status as receipt_status']);
    }

    private function kinds(): array
    {
        $kinds = Entries::KINDS;
        if (! $this->books->company()->fund_accounting) {
            unset($kinds['FUND_TRANSFER']);
        }

        return array_map(fn ($k) => __($k), $kinds);
    }

    private function form(Request $request, ?object $entry, ?int $id)
    {
        $b = $this->books;
        $kinds = $this->kinds();
        $ask = fn (string $name, $default) => $request->old($name) ?? $request->query($name === 'template_id' ? 'head' : $name) ?? $default;
        $kind = $ask('kind', $entry->kind ?? 'INCOME');
        $kind = isset($kinds[$kind]) ? $kind : 'INCOME';
        $heads = $b->table('entry_template')->where('kind', $kind)->where('is_active', true)->orderBy('sort')->orderBy('code')->get();
        $head = $heads->firstWhere('id', $ask('template_id', $entry->template_id ?? null));

        return Screens::page($id === null ? __('New entry') : __('Change entry'), 'entry-form', [
            'id' => $id, 'entry' => $entry, 'kind' => $kind, 'kinds' => $kinds, 'heads' => $heads->pluck('name', 'id'), 'head' => $head,
            'ready' => $head !== null || ! in_array($kind, ['INCOME', 'EXPENSE'], true),
            'money' => $b->moneyAccounts(), 'funds' => $b->company()->fund_accounting ? $b->funds() : collect(),
            'parties' => $head === null || $head->party_rule === 'NONE' ? collect() : $b->parties($head->party_type),
            'centres' => $head === null || $head->cost_centre_rule === 'NONE' ? collect() : $b->costCentres(),
            'fund' => $head->fund_id ?? $b->defaultFund(), 'party' => $request->query('party'), 'month' => $request->query('month'),
            'custom' => app(CustomFields::class)->of('ENTRY'), 'customValues' => $entry === null || $entry->custom_values === null ? [] : json_decode($entry->custom_values, true),
            'submission' => $request->old('submission_id') ?? (string) Str::uuid(), 'replaces' => $id === null ? $entry->id ?? null : null,
            'warnings' => session('hisab_warnings', []),
        ]);
    }

    private function save(Request $request, Entries $entries, ?int $id)
    {
        $max = (int) config('hisab.files.max_kb');
        $data = $request->validate([
            'submission_id' => ['required', 'uuid'], 'replaces_id' => ['nullable', 'integer'], 'kind' => ['required', Rule::in(array_keys($this->kinds()))],
            'template_id' => ['nullable', 'integer'], 'date' => ['required', 'date_format:Y-m-d'], 'amount' => ['required', 'string', 'max:30'],
            'money_account_id' => ['nullable', 'integer'], 'to_money_account_id' => ['nullable', 'integer'], 'fund_id' => ['nullable', 'integer'], 'to_fund_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'], 'cost_centre_id' => ['nullable', 'integer'], 'bill_month' => ['nullable', 'string', 'max:7'],
            'instrument_no' => ['nullable', 'string', 'max:30'], 'reference' => ['nullable', 'string', 'max:60'], 'narration' => ['nullable', 'string', 'max:300'],
            'custom' => ['nullable', 'array'], 'files' => ['nullable', 'array', 'max:10'], 'files.*' => ['file', 'max:'.$max],
        ]);

        return $this->attempt(
            fn () => $entries->save($data, Screens::actor(), $request->boolean('accepted'), $request->file('files') ?? [], $id),
            function (int $id) {
                $posted = $this->books->find('entry', $id);

                return [route('hisab.entries.show', $id), $posted->status === 'POSTED' ? __('Entry :number posted.', ['number' => $posted->voucher_no]) : __('Entry sent for approval.')];
            });
    }
}
