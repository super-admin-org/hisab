@php($n = fn ($v) => number_format((float) $v, 2))
<form method="get" class="row">
    @if ($report === 'ledger')
        <div class="col-auto" data-manual="report-account"><label class="form-label" for="account">{{ __('Ledger') }}</label>
            <select class="form-select" id="account" name="account">
                @foreach ($ledgers as $code => $label)
                    <option value="{{ $code }}" {{ $account === (string) $code ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select></div>
    @endif
    <div class="col-auto" data-manual="report-dates"><label class="form-label" for="from">{{ __('From') }}</label><input class="form-control" type="date" id="from" name="from" value="{{ $from }}"></div>
    <div class="col-auto"><label class="form-label" for="to">{{ __('To') }}</label><input class="form-control" type="date" id="to" name="to" value="{{ $to }}"></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Show') }}</button></div>
</form>

@if ($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
@elseif ($data !== null)
<div class="table-responsive my-3" data-manual="report-{{ $report }}">
@if ($report === 'trial-balance')
    <table class="table">
        <thead><tr><th>{{ __('Code') }}</th><th>{{ __('Ledger') }}</th><th class="text-end">{{ __('Opening') }}</th><th class="text-end">{{ __('Debit') }}</th><th class="text-end">{{ __('Credit') }}</th><th class="text-end">{{ __('Closing') }}</th></tr></thead>
        <tbody>
        @foreach ($data as $r)
            <tr><td>{{ $r['code'] }}</td><td><a href="{{ route('hisab.reports', ['report' => 'ledger', 'account' => $r['code'], 'from' => $from, 'to' => $to]) }}">{{ $r['name'] }}</a></td>
                <td class="text-end">{{ $n($r['opening']) }}</td><td class="text-end">{{ $n($r['period_dr']) }}</td><td class="text-end">{{ $n($r['period_cr']) }}</td><td class="text-end">{{ $n($r['closing']) }}</td></tr>
        @endforeach
            <tr><th colspan="2">{{ __('Total') }}</th>
                @foreach (['opening', 'period_dr', 'period_cr', 'closing'] as $c)<th class="text-end">{{ $n($sum($data, $c)) }}</th>@endforeach</tr>
        </tbody>
    </table>
    <p class="text-muted">{{ __('Opening and closing: debit is positive, credit is negative.') }}</p>
@elseif ($report === 'ledger')
    <table class="table">
        <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Number') }}</th><th>{{ __('Narration') }}</th><th class="text-end">{{ __('Debit') }}</th><th class="text-end">{{ __('Credit') }}</th><th class="text-end">{{ __('Balance') }}</th></tr></thead>
        <tbody>
            <tr><th colspan="5">{{ __('Opening') }}</th><th class="text-end">{{ $n($data['opening']) }}</th></tr>
        @foreach ($data['lines'] as $r)
            <tr><td class="text-nowrap">{{ $r['voucher_date'] }}</td><td><a href="{{ route('hisab.vouchers.show', $r['entry_id']) }}">{{ $r['voucher_no'] }}</a></td><td>{{ $r['line_narration'] ?? $r['narration'] }}</td>
                <td class="text-end">{{ $n($r['debit']) }}</td><td class="text-end">{{ $n($r['credit']) }}</td><td class="text-end">{{ $n($r['balance']) }}</td></tr>
        @endforeach
            <tr><th colspan="5">{{ __('Closing') }}</th><th class="text-end">{{ $n($data['closing']) }}</th></tr>
        </tbody>
    </table>
@elseif ($report === 'day-book')
    <table class="table">
        <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Number') }}</th><th>{{ __('Ledger') }}</th><th>{{ __('Narration') }}</th><th class="text-end">{{ __('Debit') }}</th><th class="text-end">{{ __('Credit') }}</th></tr></thead>
        <tbody>
        @foreach ($data as $r)
            <tr><td class="text-nowrap">{{ $r['voucher_date'] }}</td><td><a href="{{ route('hisab.vouchers.show', $r['entry_id']) }}">{{ $r['voucher_no'] }}</a></td><td>{{ $r['account'] }} {{ $r['account_name'] }}</td><td>{{ $r['narration'] }}</td>
                <td class="text-end">{{ $n($r['debit']) }}</td><td class="text-end">{{ $n($r['credit']) }}</td></tr>
        @endforeach
            <tr><th colspan="4">{{ __('Total') }}</th><th class="text-end">{{ $n($sum($data, 'debit')) }}</th><th class="text-end">{{ $n($sum($data, 'credit')) }}</th></tr>
        </tbody>
    </table>
@else
    <table class="table">
        <tbody>
            <tr><th colspan="2">{{ __('Opening cash and bank') }}</th><th class="text-end">{{ $n($data['totals']['opening']) }}</th></tr>
        @foreach (['receipts' => __('Receipts'), 'payments' => __('Payments')] as $side => $label)
            <tr><th colspan="3">{{ $label }}</th></tr>
            @foreach ($data[$side] as $r)
                <tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}{{ $r['fund'] ? ' · '.$r['fund'] : '' }}</td><td class="text-end">{{ $n($r['amount']) }}</td></tr>
            @endforeach
            <tr><th colspan="2">{{ __('Total') }}</th><th class="text-end">{{ $n($data['totals'][$side]) }}</th></tr>
        @endforeach
            <tr><th colspan="2">{{ __('Closing cash and bank') }}</th><th class="text-end">{{ $n($data['totals']['closing']) }}</th></tr>
        </tbody>
    </table>
@endif
</div>
@endif
