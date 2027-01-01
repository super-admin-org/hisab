<?php

namespace SuperAdmin\Admin\Hisab\Http;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use SuperAdmin\Admin\Hisab\Books;
use SuperAdmin\Admin\Hisab\Layouts;
use SuperAdmin\Admin\Hisab\Screens;

class SettingController extends Controller
{
    public function edit()
    {
        $values = [];
        foreach (array_keys(Books::SETTINGS) as $name) {
            $values[$name] = $this->books->setting($name);
        }

        return Screens::page(__('Settings'), 'settings', ['values' => $values, 'fields' => self::fields()]);
    }

    public function update(Request $request)
    {
        $rules = [];
        foreach (self::fields() as $name => [, $type, $given, $options]) {
            $rules[$name] = $options === null ? $given : ['required', Rule::in($options->keys()->all())];
        }
        $data = $request->validate($rules + ['logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:200']]);

        $values = [];
        foreach (self::fields() as $name => [, $type]) {
            $values[$name] = $type === 'check' ? $request->boolean($name) : ($type === 'number' || $name === 'statement_layout' ? (int) ($data[$name] ?? 0) : (string) ($data[$name] ?? ''));
        }
        if (($logo = $request->file('logo')) !== null) {
            $values['logo'] = 'data:'.($logo->guessExtension() === 'png' ? 'image/png' : 'image/jpeg').';base64,'.base64_encode(file_get_contents($logo->getRealPath()));
        } elseif ($request->boolean('remove_logo')) {
            $values['logo'] = '';
        }
        $this->books->saveSettings($values);

        return redirect()->route('hisab.settings')->with('hisab', __('Saved.'));
    }

    /** As in Setup: name => [label, type, rules, options]. */
    private static function fields(): array
    {
        $text = ['nullable', 'string', 'max:300'];
        $options = fn (array $o) => collect($o)->map(fn ($t) => __($t));

        return [
            'address' => ['Address', 'text', $text, null], 'phone' => ['Phone', 'text', $text, null], 'signatures' => ['Signatures under prints, with commas', 'text', $text, null],
            'grouping' => ['Commas in amounts', 'select', [], collect(['INTL' => '1,234,567.00', 'SOUTH_ASIAN' => '12,34,567.00'])],
            'digits' => ['Digits', 'select', [], collect(['LATN' => '0123456789', 'BENG' => '০১২৩৪৫৬৭৮৯'])],
            'entry_approval' => ['Entries that need approval', 'select', [], $options(['ALL' => 'All', 'TEMPLATE' => 'Only above the limit of their head'])],
            'self_approval' => ['People may approve their own work', 'check', ['nullable'], null],
            'backdate_days' => ['Oldest entry in days (0: no limit)', 'number', ['nullable', 'integer', 'between:0,3650'], null],
            'duplicate_days' => ['Days to look for the same entry', 'number', ['nullable', 'integer', 'between:0,365'], null],
            'negative_cash' => ['When an account would go below zero', 'select', [], $options(['WARN' => 'Warn', 'BLOCK' => 'Refuse', 'ALLOW' => 'Allow'])],
            'payroll_mode' => ['Salaries count as expense', 'select', [], $options(['CASH' => 'When they are paid', 'ACCRUE' => 'In the month they are for'])],
            'dues_mode' => ['Dues count as income', 'select', [], $options(['CASH' => 'When they are paid', 'ACCRUE' => 'In the month they are for'])],
            'statement_layout' => ['Statement to publish', 'select', [], collect([0 => __('Monthly statement')])->union(app(Layouts::class)->names())],
        ];
    }
}
