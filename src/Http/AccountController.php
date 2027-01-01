<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use SuperAdmin\Admin\Hisab\Chart;
use SuperAdmin\Admin\Hisab\Screens;

class AccountController extends Controller
{
    public function __construct(private Chart $chart) {}

    public function index(Request $request)
    {
        $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']]);
        $asOf = $request->input('as_of') ?? now()->toDateString();

        return Screens::page(__('Chart of accounts'), 'accounts', ['accounts' => $this->chart->tree($asOf), 'asOf' => $asOf]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:20'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'name' => ['required', 'string', 'max:150'],
        ]);
        try {
            $this->chart->addLedger($data['group'], $data['code'], $data['name'], Screens::actor());
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors($e->getMessage());
        }

        return redirect()->route('hisab.accounts')->with('hisab', __('Ledger :code added.', ['code' => $data['code']]));
    }

    public function update(Request $request, string $code)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);
        try {
            $this->chart->update($code, $data['name'], $request->boolean('is_active'), Screens::actor());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors($e->getMessage());
        }

        return redirect()->route('hisab.accounts')->with('hisab', __('Account :code saved.', ['code' => $code]));
    }
}
