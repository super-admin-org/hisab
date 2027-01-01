<table class="table" data-manual="voucher-head">
    <tbody>
        <tr><th>{{ __('Type') }}</th><td>{{ $voucher->type }}</td><th>{{ __('Status') }}</th><td>{{ __(ucfirst(strtolower($voucher->status))) }}</td></tr>
        <tr><th>{{ __('Date') }}</th><td>{{ $voucher->voucher_date }}</td><th>{{ __('Reference') }}</th><td>{{ $voucher->reference }}</td></tr>
        <tr><th>{{ __('Narration') }}</th><td colspan="3">{{ $voucher->narration }}</td></tr>
        <tr><th>{{ __('Entered by') }}</th><td>{{ $voucher->created_by }}</td><th>{{ __('Approved by') }}</th><td>{{ $voucher->approved_by }}</td></tr>
        @if ($voucher->reversal_of_id || $voucher->reversed_by_id)
            <tr><th>{{ $voucher->reversal_of_id ? __('Reversal of') : __('Reversed by') }}</th>
                <td colspan="3"><a href="{{ route('hisab.vouchers.show', $voucher->reversal_of_id ?? $voucher->reversed_by_id) }}">{{ __('Open voucher') }}</a></td></tr>
        @endif
    </tbody>
</table>
<div class="table-responsive" data-manual="voucher-body">
<table class="table">
    <thead><tr><th>{{ __('Ledger') }}</th><th>{{ __('Details') }}</th><th class="text-end">{{ __('Debit') }}</th><th class="text-end">{{ __('Credit') }}</th></tr></thead>
    <tbody>
    @foreach ($lines as $l)
        <tr><td>{{ $l->code }} {{ $l->name }}</td>
            <td>{{ implode(' · ', array_filter([$l->party, $l->cost_centre, $l->fund, $l->line_narration])) }}</td>
            <td class="text-end">{{ $l->debit > 0 ? \SuperAdmin\Admin\Hisab\Format::money($l->debit) : '' }}</td>
            <td class="text-end">{{ $l->credit > 0 ? \SuperAdmin\Admin\Hisab\Format::money($l->credit) : '' }}</td></tr>
    @endforeach
        <tr><th colspan="2">{{ __('Total') }}</th><th class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($voucher->total) }}</th><th class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($voucher->total) }}</th></tr>
    </tbody>
</table>
</div>
@if ($voucher->status === 'SUBMITTED')
    <div class="row">
        @if ($mayApprove)
            <form class="col-auto" method="post" action="{{ route('hisab.vouchers.act', [$voucher->id, 'approve']) }}">@csrf
                <button class="btn btn-primary" data-manual="voucher-approve">{{ __('Approve and post') }}</button></form>
        @else
            <p class="col-auto" data-manual="voucher-wait">{{ __('Another user must approve this voucher.') }}</p>
        @endif
        <form class="col-auto" method="post" action="{{ route('hisab.vouchers.act', [$voucher->id, 'cancel']) }}">@csrf
            <button class="btn btn-light" data-manual="voucher-cancel">{{ __('Cancel voucher') }}</button></form>
    </div>
@elseif ($source !== null)
    <p data-manual="voucher-source"><a href="{{ route($source[0], $source[1]) }}">{{ __('Open the page that made this voucher') }}</a></p>
@elseif ($voucher->status === 'POSTED')
    <form class="row" data-manual="voucher-reverse" method="post" action="{{ route('hisab.vouchers.act', [$voucher->id, 'reverse']) }}">
        @csrf
        <div class="col-auto"><label class="form-label" for="date">{{ __('Reversal date') }}</label>
            <input class="form-control" type="date" id="date" name="date" value="{{ old('date', now()->toDateString()) }}" required></div>
        <div class="col-auto"><label class="form-label" for="reason">{{ __('Reason') }}</label>
            <input class="form-control" id="reason" name="reason" value="{{ old('reason') }}" maxlength="300" required></div>
        <div class="col-auto"><button class="btn btn-light">{{ __('Reverse') }}</button></div>
    </form>
@endif
