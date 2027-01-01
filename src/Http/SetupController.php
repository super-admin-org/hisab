<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\CustomFields;
use SuperAdmin\Admin\Hisab\Screens;
use SuperAdmin\Admin\Hisab\Setup;

class SetupController extends Controller
{
    public function __construct(protected Books $books, private Setup $setup) {}

    public function index(Request $request)
    {
        $page = $this->name($request);
        $request->validate(['edit' => ['nullable', 'integer']]);
        $rows = $this->setup->rows($page);
        $edit = $request->filled('edit') ? $rows->firstWhere('id', $request->input('edit')) ?? abort(404) : null;
        $custom = $page === 'parties' ? app(CustomFields::class)->of('PARTY') : collect();

        return Screens::page(__(Setup::PAGES[$page]), 'setup', [
            'page' => $page, 'rows' => $rows, 'edit' => $edit, 'fields' => $this->setup->fields($page), 'fixed' => $edit === null ? [] : $this->setup->fixed($page),
            'custom' => $custom, 'customValues' => $edit === null || ($edit->custom_values ?? null) === null ? [] : json_decode($edit->custom_values, true),
            'off' => $page === 'funds' && ! $this->books->company()->fund_accounting, 'manual' => 'setup-'.$page,
        ]);
    }

    public function save(Request $request)
    {
        $page = $this->name($request);
        $id = $request->validate(['id' => ['nullable', 'integer']])['id'] ?? null;
        $labels = array_map(fn ($f) => __($f[0]), $this->setup->fields($page));
        $data = $request->validate($this->setup->rules($page, $id === null) + ['custom' => ['nullable', 'array'], 'pay_from' => ['nullable', 'date_format:Y-m-d']], [], $labels);

        return $this->attempt(fn () => $this->setup->save($page, $data + $request->only(array_keys($this->setup->fields($page))), $id === null ? null : (int) $id, Screens::actor()),
            fn () => [route('hisab.setup.'.$page), __('Saved.')]);
    }

    public function heads()
    {
        return $this->attempt(fn () => $this->setup->headsFromChart(Screens::actor()), fn (int $n) => [route('hisab.setup.heads'), __(':count heads made.', ['count' => $n])]);
    }

    /** The last part of the address. Routes have names of their own, so that each list has its own manual. */
    private function name(Request $request): string
    {
        $uri = explode('/', $request->route()->uri());

        return end($uri);
    }
}
