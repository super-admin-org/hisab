@php($f = \SuperAdmin\Admin\Hisab\Format::class)
@if ($r->status !== 'ISSUED')
    <p class="cancelled">{{ __('Cancelled') }}: {{ $r->cancel_reason }}@if ($r->replaced_by_no) · {{ __('Replaced by :number', ['number' => $r->replaced_by_no]) }}@endif</p>
@endif
<table>
    <tr><th>{{ __('Number') }}</th><td>{{ $f::digits($r->receipt_no) }}</td><th>{{ __('Date') }}</th><td>{{ $f::digits($r->receipt_date) }}</td></tr>
    <tr><th>{{ __('Received from') }}</th><td colspan="3">{{ $r->received_from ?? '—' }}</td></tr>
    <tr><th>{{ __('For') }}</th><td colspan="3">{{ $r->purpose }}@if ($entry->bill_month) · {{ $f::digits($entry->bill_month) }}@endif</td></tr>
    <tr><th>{{ __('Amount') }}</th><td colspan="3"><strong>{{ $f::money($r->amount) }}</strong><br>{{ $f::words($r->amount) }}</td></tr>
    @if ($entry->instrument_no)<tr><th>{{ __('Cheque number') }}</th><td colspan="3">{{ $entry->instrument_no }}</td></tr>@endif
</table>
@if ($check)<table class="plain"><tr><td style="width: 110px"><img src="{{ $qr }}" alt="" style="width: 100px; height: 100px"></td>
    <td>{{ __('Scan the code to check this receipt, or open') }}<br><small>{{ $check }}</small></td></tr></table>@endif
