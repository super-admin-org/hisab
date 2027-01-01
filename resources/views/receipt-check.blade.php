@php($f = \SuperAdmin\Admin\Hisab\Format::class)
@if ($r->status === 'ISSUED')
    <p>{{ __('This receipt is real. Compare it with the paper in your hand.') }}</p>
@else
    <p class="cancelled">{{ __('This receipt is cancelled.') }}</p>
@endif
<table>
    <tr><th>{{ __('Number') }}</th><td>{{ $f::digits($r->receipt_no) }}</td></tr>
    <tr><th>{{ __('Date') }}</th><td>{{ $f::digits($r->receipt_date) }}</td></tr>
    <tr><th>{{ __('Amount') }}</th><td>{{ $f::money($r->amount) }}</td></tr>
</table>
