@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
@php($draft = $r->status === 'DRAFT')
<div data-manual="bank-statement">@include('hisab::bank-statement')</div>
<p><a href="{{ route('hisab.bank.show', [$r->id, 'print' => 1]) }}" target="_blank" rel="noopener">{{ __('Print') }}</a></p>
<form method="post" action="{{ route('hisab.bank.update', $r->id) }}">@csrf @method('put')
    @if ($draft)<div class="row">@include('hisab::field', ['name' => 'balance', 'label' => __('Balance on the statement'), 'type' => 'money', 'required' => true, 'value' => $r->statement_balance])</div>@endif
    <div class="table-responsive" data-manual="bank-lines">
    <table class="table">
        <thead><tr><th>{{ __('On the statement') }}</th><th>{{ __('Date') }}</th><th>{{ __('Number') }}</th><th>{{ __('Narration') }}</th><th>{{ __('Cheque number') }}</th><th class="text-end">{{ __('Money in') }}</th><th class="text-end">{{ __('Money out') }}</th></tr></thead>
        <tbody>
        @foreach ($lines as $l)
            <tr><td><input type="checkbox" name="lines[]" value="{{ $l->id }}" {{ $l->cleared ? 'checked' : '' }} {{ $draft ? '' : 'disabled' }} aria-label="{{ $l->voucher_no }}"></td>
                <td class="text-nowrap">{{ $l->voucher_date }}</td><td><a href="{{ route('hisab.vouchers.show', $l->entry_id) }}">{{ $l->voucher_no }}</a></td><td>{{ $l->narration }}</td><td>{{ $l->instrument_no }}</td>
                <td class="text-end">{{ $l->debit > 0 ? $m($l->debit) : '' }}</td><td class="text-end">{{ $l->credit > 0 ? $m($l->credit) : '' }}</td></tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @if ($draft)
        <button class="btn btn-light" data-manual="bank-save">{{ __('Save and work out') }}</button>
        <button class="btn btn-primary" name="finish" value="1" data-manual="bank-finish">{{ __('Save and finish') }}</button>
    @endif
</form>
@if ($draft)
    <form method="post" action="{{ route('hisab.bank.discard', $r->id) }}" style="margin-top: 12px">@csrf @method('delete')<button class="btn btn-light">{{ __('Delete this reconciliation') }}</button></form>
@endif
