<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use SuperAdmin\Admin\Hisab\Imports;
use SuperAdmin\Admin\Hisab\Screens;

class ImportController extends Controller
{
    public function index(Request $request, Imports $imports)
    {
        $template = $request->query('template');
        if (is_string($template) && isset(Imports::KINDS[$template])) {
            $line = implode(',', array_map(fn ($c) => rtrim($c, '*'), $imports->columns($template)));

            return response("\u{FEFF}".$line."\r\n", 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$template.'.csv"']);
        }

        return $this->page($imports, null, null, null);
    }

    public function check(Request $request, Imports $imports)
    {
        $data = $request->validate(['kind' => $this->kind(), 'file' => ['required', 'file', 'max:2048'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $csv = (string) file_get_contents($request->file('file')->getRealPath());
        try {
            $rows = $imports->check($data['kind'], $csv);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors($e->getMessage());
        }

        return $this->page($imports, $data['kind'], $rows, $csv, $data['date'] ?? null);
    }

    public function commit(Request $request, Imports $imports)
    {
        // The file travels with the page, as text, and every row is checked again.
        $data = $request->validate(['kind' => $this->kind(), 'csv' => ['required', 'string', 'max:3000000'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $csv = base64_decode($data['csv'], true);

        $done = $this->attempt(fn () => $imports->commit($data['kind'], $csv === false ? '' : $csv, Screens::actor(), $data['date'] ?? null), fn (int $n) => $data['kind'] === 'opening'
            ? [route('hisab.vouchers.show', $n), __('Opening balances sent for approval.')]
            : [route('hisab.import'), __(':count rows imported.', ['count' => $n])]);

        // "Back" would be the check, which only takes a file.
        return session()->has('errors') ? $done->setTargetUrl(route('hisab.import')) : $done;
    }

    /** Opening balances typed on the page. */
    public function opening(Imports $imports)
    {
        $accounts = $this->books->table('account')->where('is_group', false)->where('is_active', true)->whereIn('class', ['ASSET', 'LIABILITY', 'EQUITY'])->orderBy('code')->get(['code', 'name', 'is_control', 'party_type', 'class']);

        return Screens::page(__('Opening balances'), 'opening', [
            'plain' => $accounts->where('is_control', false), 'control' => $accounts->where('is_control', true)->mapWithKeys(fn ($a) => [$a->code => $a->code.' '.$a->name]),
            'parties' => $this->books->table('party')->where('is_active', true)->orderBy('code')->get(['code', 'name'])->mapWithKeys(fn ($p) => [$p->code => $p->code.' '.$p->name]),
            'date' => $imports->openingDate(),
            'voucher' => $this->books->table('journal_entry')->where('source_module', 'OPENING')->whereIn('status', ['SUBMITTED', 'APPROVED', 'POSTED'])->value('id'),
        ]);
    }

    public function storeOpening(Request $request, Imports $imports)
    {
        $text = ['nullable', 'string', 'max:30'];
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'rows' => ['required', 'array', 'max:1000'],
            'rows.*.code' => ['nullable', 'string', 'max:20'], 'rows.*.debit' => $text, 'rows.*.credit' => $text, 'rows.*.party' => $text]);

        return $this->attempt(function () use ($imports, $data) {
            $filled = array_filter($data['rows'], fn ($r) => filled($r['debit'] ?? null) || filled($r['credit'] ?? null));

            return $this->books->write(fn () => $imports->opening(array_values(array_map(
                fn ($r) => $imports->openingRow((string) ($r['code'] ?? ''), $r['debit'] ?? null, $r['credit'] ?? null, $r['party'] ?? null), $filled)), $data['date'], Screens::actor()));
        }, fn (int $id) => [route('hisab.vouchers.show', $id), __('Opening balances sent for approval.')]);
    }

    private function kind(): array
    {
        return ['required', Rule::in(array_keys(Imports::KINDS))];
    }

    private function page(Imports $imports, ?string $kind, ?array $rows, ?string $csv, ?string $date = null)
    {
        return Screens::page(__('Import'), 'import', [
            'kinds' => collect(Imports::KINDS)->map(fn ($k) => __($k)), 'columns' => array_map(fn ($k) => $imports->columns($k), array_combine($k = array_keys(Imports::KINDS), $k)),
            'kind' => $kind, 'rows' => $rows, 'csv' => $csv === null ? null : base64_encode($csv), 'date' => $date, 'bad' => count(array_filter($rows ?? [], fn ($r) => $r['errors'] !== [])),
        ]);
    }
}
