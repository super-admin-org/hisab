@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
@php($open = $status === 'OPEN')
@php($mark = fn ($done) => $done ? '✔' : '○')
<form method="get" class="row" data-manual="close-month">
    @include('hisab::field', ['name' => 'month', 'label' => __('Month, like 2026-08'), 'type' => 'month', 'required' => true, 'value' => $month])
    <div class="col-auto"><button class="btn btn-light">{{ __('Show') }}</button></div>
    <div class="col-auto">{{ __('State') }}: <strong>{{ $status === null ? __('No fiscal year covers this month.') : ['OPEN' => __('Open'), 'SOFT_LOCK' => __('Closed'), 'LOCKED' => __('Locked')][$status] }}</strong></div>
</form>
@if ($status !== null)
<table class="table">
    <tbody>
    <tr data-manual="close-waiting"><td>{{ $mark($done['waiting']) }}</td><th>{{ __('Nothing waits') }}</th><td>@if ($waiting > 0){{ __(':count entries or vouchers wait for approval.', ['count' => $waiting]) }} <a href="{{ route('hisab.approvals') }}">{{ __('Approvals') }}</a>@endif</td></tr>
    <tr data-manual="close-cash"><td>{{ $mark($done['cash']) }}</td><th>{{ __('Count the cash') }}</th><td>
        @foreach ($cash as $a){{ $a['name'] }}: {{ $m($a['balance']) }}<br>@endforeach
        {{ __('The books say :amount.', ['amount' => $m($book)]) }}
        @if ($row && $row->cash_at)<br>{{ __('Counted: :amount by :user', ['amount' => $m($row->cash_counted), 'user' => $row->cash_by]) }}@if (! \OpenHisab\Support\Money::of($row->cash_counted)->isEqualTo(\OpenHisab\Support\Money::of($row->cash_book))) <strong>{{ __('This is different from the books.') }}</strong>@endif @endif
        @if ($open)<form method="post" class="row" action="{{ route('hisab.close.step', [$month, 'cash']) }}">@csrf @include('hisab::field', ['name' => 'counted', 'label' => __('Cash counted'), 'type' => 'money', 'required' => true])<button class="btn btn-light">{{ __('Save') }}</button></form>@endif</td></tr>
    <tr data-manual="close-bank"><td>{{ $mark($done['bank']) }}</td><th>{{ __('Check the bank') }}</th><td>
        @foreach ($bank as $a){{ $a['name'] }}: {{ $m($a['balance']) }}<br>@endforeach
        <a href="{{ route('hisab.bank') }}">{{ __('Bank reconciliation') }}</a>
        @if ($open)<form method="post" action="{{ route('hisab.close.step', [$month, 'bank']) }}">@csrf<button class="btn btn-light">{{ __('The bank is checked') }}</button></form>@endif</td></tr>
    <tr data-manual="close-warnings"><td>{{ $mark($done['warnings']) }}</td><th>{{ __('Read the warnings') }}</th><td>
        @forelse ($warnings as $w)<a href="{{ route('hisab.entries.show', $w->id) }}">{{ $w->voucher_no }}</a> {{ $w->narration }}: {{ implode(' ', json_decode($w->warnings, true)) }}<br>@empty{{ __('No warnings.') }}@endforelse
        @if ($open && $warnings->isNotEmpty())<form method="post" action="{{ route('hisab.close.step', [$month, 'warnings']) }}">@csrf<button class="btn btn-light">{{ __('I have read them') }}</button></form>@endif</td></tr>
    <tr data-manual="close-checks"><td>{{ $mark($done['checks']) }}</td><th>{{ __('Check the books') }}</th><td>
        @if ($row && $row->checks_at){{ (int) $row->findings === 0 ? __('No faults found.') : __(':count faults found. Ask your developer to run hisab:check.', ['count' => $row->findings]) }}@endif
        @if ($open)<form method="post" action="{{ route('hisab.close.step', [$month, 'checks']) }}">@csrf<button class="btn btn-light">{{ __('Check now') }}</button></form>@endif</td></tr>
    <tr data-manual="close-finish"><td>{{ $mark(! $open) }}</td><th>{{ __('Close the month') }}</th><td>{{ __('After this nobody can enter into the month.') }}
        @if ($open && $ready)<form method="post" action="{{ route('hisab.close.step', [$month, 'finish']) }}">@csrf<button class="btn btn-primary">{{ __('Close the month') }}</button></form>@endif</td></tr>
    <tr data-manual="close-approve"><td>{{ $mark($approved) }}</td><th>{{ __('Approve the month') }}</th><td>
        @if ($approved){{ $row->approved_by }} · {{ $row->approved_note }}@endif
        @if ($status === 'SOFT_LOCK' && ! $approved)<form method="post" class="row" action="{{ route('hisab.approvals.close', [$month, 'approve']) }}">@csrf @include('hisab::field', ['name' => 'text', 'label' => __('Note, such as the date of the meeting'), 'type' => 'text'])<button class="btn btn-primary">{{ __('Approve') }}</button></form>@endif
        @if ($status === 'SOFT_LOCK' && $approved)<form method="post" action="{{ route('hisab.approvals.close', [$month, 'lock']) }}">@csrf<button class="btn btn-primary">{{ __('Lock the month') }}</button></form>@endif</td></tr>
    </tbody>
</table>
@if (! $open)
    <h3>{{ __('Monthly statement') }}</h3>
    <div class="row" data-manual="close-publish">
        <a class="btn btn-light" href="{{ $layout ? route('hisab.reports.own.show', [$layout, 'from' => $from, 'to' => $to, 'print' => 1]) : route('hisab.reports', ['report' => 'monthly', 'from' => $from, 'to' => $to, 'print' => 1]) }}" target="_blank" rel="noopener">{{ __('Print') }}</a>
        <form method="post" action="{{ route('hisab.approvals.close', [$month, 'publish']) }}">@csrf<button class="btn btn-light">{{ __('Publish') }}</button></form>
        @if ($published)<form method="post" action="{{ route('hisab.approvals.close', [$month, 'withdraw']) }}">@csrf<button class="btn btn-light">{{ __('Withdraw') }}</button></form>
            <div>{{ __('Version :version is published.', ['version' => $published->version]) }} @if ($link)<a href="{{ $link }}" target="_blank" rel="noopener">{{ $link }}</a>@else{{ __('Public pages are switched off in the configuration.') }}@endif</div>@endif
    </div>
    <form method="post" class="row" action="{{ route('hisab.approvals.close', [$month, 'reopen']) }}" data-manual="close-reopen">@csrf
        @include('hisab::field', ['name' => 'text', 'label' => __('Why open the month again?'), 'type' => 'text', 'required' => true])<div class="col-auto"><button class="btn btn-light">{{ __('Open again') }}</button></div></form>
@endif
<details data-manual="close-compare" {{ $compared ? 'open' : '' }}><summary>{{ __('Compare with your old books') }}</summary>
    @if ($compared)
        <table class="table"><thead><tr><th></th><th class="text-end">{{ __('Old books') }}</th><th class="text-end">{{ __('Here') }}</th><th></th></tr></thead><tbody>
        @foreach (['receipts' => __('Receipts'), 'payments' => __('Payments'), 'closing' => __('Closing cash and bank')] as $k => $label)
            <tr><td>{{ $label }}</td><td class="text-end">{{ $m($compared[$k]['theirs']) }}</td><td class="text-end">{{ $m($compared[$k]['ours']) }}</td><td>{{ $compared[$k]['theirs'] === $compared[$k]['ours'] ? '✔' : __('Different') }}</td></tr>
        @endforeach
        </tbody></table>
    @endif
    @if ($open)<form method="post" class="row" action="{{ route('hisab.close.step', [$month, 'compared']) }}">@csrf
        @foreach (['receipts' => __('Receipts'), 'payments' => __('Payments'), 'closing' => __('Closing cash and bank')] as $k => $label)@include('hisab::field', ['name' => $k, 'label' => $label, 'type' => 'money', 'value' => $compared[$k]['theirs'] ?? null])@endforeach
        <button class="btn btn-light">{{ __('Compare') }}</button></form>@endif
</details>
@endif
