@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
@if (! $started)
    <p class="alert alert-success" data-manual="overview-start">{{ __('Start here: make the income and expense heads, then enter what you receive and pay.') }} <a href="{{ route('hisab.setup.heads') }}">{{ __('Income and expense heads') }}</a></p>
@endif
<div class="row" data-manual="overview-new">
    @foreach (['INCOME' => __('Receive money'), 'EXPENSE' => __('Pay money'), 'TRANSFER' => __('Move money')] as $kind => $label)
        <a class="btn btn-primary" href="{{ route('hisab.entries.create', ['kind' => $kind]) }}">{{ $label }}</a>
    @endforeach
</div>
<div class="row" style="align-items: flex-start">
    <div class="col" data-manual="overview-money"><h3>{{ __('Cash and bank') }}</h3>
        <table class="table"><tbody>
        @foreach ($money as $a)
            <tr><td><a href="{{ route('hisab.reports', ['report' => 'ledger', 'account' => $a['code']]) }}">{{ $a['name'] }}</a></td><td class="text-end">{{ $m($a['balance']) }}</td></tr>
        @endforeach
            <tr><th>{{ __('Total') }}</th><th class="text-end">{{ $m(\SuperAdmin\Admin\Hisab\Books::sum($money->pluck('balance'))) }}</th></tr>
        </tbody></table></div>
    <div class="col" data-manual="overview-waiting"><h3>{{ __('To do') }}</h3>
        <table class="table"><tbody>
        @foreach ($waiting as $w)
            <tr><td><a href="{{ $w['url'] }}">{{ $w['label'] }}</a></td><td class="text-end">{{ $w['count'] }}</td></tr>
        @endforeach
            <tr><td><a href="{{ route('hisab.dues') }}">{{ __('Dues to collect') }}</a></td><td class="text-end">{{ $m($due) }}</td></tr>
            <tr><td><a href="{{ route('hisab.close') }}">{{ __('Next month to close') }}</a></td><td class="text-end">{{ $close }}</td></tr>
        </tbody></table></div>
    @if ($funds)
        <div class="col"><h3>{{ __('Funds') }}</h3>
            <table class="table"><tbody>
            @foreach ($funds as $f)
                <tr><td>{{ $f['name'] }}</td><td class="text-end">{{ $m($f['balance']) }}</td></tr>
            @endforeach
            </tbody></table></div>
    @endif
</div>
<h3>{{ __('Last six months') }}</h3>
<div class="table-responsive" data-manual="overview-months">
<table class="table">
    <thead><tr><th>{{ __('Month') }}</th><th class="text-end">{{ __('Receipts') }}</th><th class="text-end">{{ __('Payments') }}</th><th class="text-end">{{ __('Difference') }}</th></tr></thead>
    <tbody>
    @foreach ($months as $month => $r)
        <tr><td>{{ $month }}</td><td class="text-end">{{ $m($r['receipts']) }}</td><td class="text-end">{{ $m($r['payments']) }}</td><td class="text-end">{{ $m($r['net']) }}</td></tr>
    @endforeach
    </tbody>
</table>
</div>
