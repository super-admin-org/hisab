@php($show = function (array $f, $value) {
    [, $type, , $options] = $f;
    if ($type === 'check') { return $value ? __('Yes') : __('No'); }
    if ($type === 'multi') { return implode(', ', array_map(fn ($i) => $options[$i] ?? '#'.$i, (array) $value)); }
    if ($type === 'money') { return $value === null ? '' : \SuperAdmin\Admin\Hisab\Format::money($value); }
    return $type === 'select' && $value !== null ? ($options[$value] ?? $value) : $value;
})
@if ($off)
    <p>{{ __('This company does not keep funds.') }}</p>
@else
@if ($page === 'heads')
    <form method="post" action="{{ route('hisab.setup.heads.chart') }}" style="margin-bottom: 16px">@csrf
        <button class="btn btn-light" data-manual="setup-heads-chart">{{ __('Make a head for every income and expense ledger') }}</button></form>
@endif
<form method="post" action="{{ route('hisab.setup.'.$page.'.save') }}" data-manual="setup-form">@csrf
    <h3>{{ $edit ? __('Change') : __('Add') }}</h3>
    @if ($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
    <div class="row">
    @foreach ($fields as $name => $f)
        @php($value = $edit ? ($edit->{$name} ?? null) : (['is_active' => true, 'sort' => 100, 'duplicate_check' => true, 'group' => 'GEN', 'party_rule' => 'OPTIONAL', 'cost_centre_rule' => 'NONE', 'bill_month_rule' => 'NONE',
            'payment_mode' => 'CASH', 'restriction' => 'UNRESTRICTED', 'sub_type' => 'BANK', 'type' => 'TEXT', 'entity' => 'ENTRY'][$name] ?? null))
        @if (in_array($name, $fixed, true))
            <div class="col-auto"><span class="form-label">{{ __($f[0]) }}</span><strong>{{ $show($f, $value) }}</strong></div>
        @else
            @include('hisab::field', ['name' => $name, 'label' => str_starts_with($name, 'pay_') ? $f[0] : __($f[0]), 'type' => $f[1], 'options' => $f[3], 'value' => $value, 'required' => in_array('required', $f[2], true)])
        @endif
    @endforeach
    @foreach ($custom as $c)
        @include('hisab::field', ['name' => 'custom['.$c->code.']', 'label' => $c->label, 'type' => ['DATE' => 'date', 'SELECT' => 'select', 'CHECKBOX' => 'check'][$c->type] ?? 'text',
            'required' => (bool) $c->is_required, 'options' => array_combine($o = \SuperAdmin\Admin\Hisab\CustomFields::choices($c), $o), 'value' => $customValues[$c->code] ?? null])
    @endforeach
    @if ($page === 'employees')@include('hisab::field', ['name' => 'pay_from', 'label' => __('New pay counts from'), 'type' => 'date'])@endif
    </div>
    <button class="btn btn-primary">{{ __('Save') }}</button>
    @if ($edit)<a class="btn btn-light" href="{{ route('hisab.setup.'.$page) }}">{{ __('Back to adding') }}</a>@endif
</form>
{{-- The first fields are enough to know a row by: with all of them, Change would be off the screen. --}}
@php($columns = array_slice($fields, 0, 7, true) + array_intersect_key($fields, ['is_active' => true]))
<div class="table-responsive" style="margin-top: 20px">
<table class="table" data-manual="setup-list">
    <thead><tr>@foreach ($columns as $name => $f)<th class="{{ $f[1] === 'money' ? 'text-end' : '' }}">{{ str_starts_with($name, 'pay_') ? $f[0] : __($f[0]) }}</th>@endforeach<th></th></tr></thead>
    <tbody>
    @forelse ($rows as $r)
        <tr class="{{ ($r->is_active ?? true) ? '' : 'text-muted' }}">@foreach ($columns as $name => $f)<td class="{{ $f[1] === 'money' ? 'text-end' : '' }}">{{ $show($f, $r->{$name} ?? null) }}</td>@endforeach
            <td><a href="{{ route('hisab.setup.'.$page, ['edit' => $r->id]) }}">{{ __('Change') }}</a></td></tr>
    @empty
        <tr><td colspan="{{ count($columns) + 1 }}">{{ __('Nothing here yet.') }}</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endif
