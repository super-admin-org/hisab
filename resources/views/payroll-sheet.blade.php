@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
<table class="table">
    <thead><tr><th>{{ __('Employee') }}</th><th>{{ __('Designation') }}</th>
        @foreach ($components as $c)<th class="text-end">{{ $c->name }}{{ $c->kind === 'DEDUCTION' ? ' (−)' : '' }}</th>@endforeach
        <th class="text-end">{{ __('To pay') }}</th>@if ($print ?? false)<th>{{ __('Signature') }}</th>@endif @if ($edit)<th>{{ __('Take out') }}</th>@endif</tr></thead>
    <tbody>
    @foreach ($lines as $l)
        <tr><td>{{ $l->name }}</td><td>{{ $l->designation }}</td>
            @foreach ($components as $c)
                @php($amount = $amounts[$l->id][$c->id] ?? '0')
                <td class="text-end">@if ($edit && in_array($c->calc, ['FIXED', 'ONE_OFF'], true))<input class="form-control text-end" style="min-width: 90px" inputmode="decimal" name="amounts[{{ $l->id }}][{{ $c->id }}]" value="{{ old("amounts.{$l->id}.{$c->id}", $amount) }}" aria-label="{{ $l->name }}, {{ $c->name }}">@else{{ $m($amount) }}@endif</td>
            @endforeach
            <td class="text-end"><strong>{{ $m($l->net) }}</strong></td>@if ($print ?? false)<td style="min-width: 110px"></td>@endif
            @if ($edit)<td><input type="checkbox" name="remove[]" value="{{ $l->id }}" aria-label="{{ __('Take out') }}: {{ $l->name }}"></td>@endif</tr>
    @endforeach
        <tr class="bold"><td colspan="2"><strong>{{ __('Total') }}</strong></td>@foreach ($components as $c)<td class="text-end">{{ $m($totals[$c->id]) }}</td>@endforeach<td class="text-end"><strong>{{ $m($total) }}</strong></td>@if (($print ?? false) || $edit)<td></td>@endif</tr>
    </tbody>
</table>
