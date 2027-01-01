<form method="post" action="{{ route('hisab.payroll.store') }}" class="row" data-manual="payroll-new">@csrf
    @include('hisab::field', ['name' => 'month', 'label' => __('Month, like 2026-08'), 'type' => 'month', 'required' => true, 'value' => now()->format('Y-m')])
    @include('hisab::field', ['name' => 'money_account_id', 'label' => __('Paid from'), 'type' => 'select', 'options' => $money, 'value' => $money->keys()->first()])
    @if ($funds->isNotEmpty())@include('hisab::field', ['name' => 'fund_id', 'label' => __('Fund'), 'type' => 'select', 'options' => $funds])@endif
    <div class="col-auto"><button class="btn btn-primary">{{ __('Make a salary run') }}</button></div>
</form>
<div class="table-responsive">
<table class="table">
    <thead><tr><th data-manual="payroll-month">{{ __('Month') }}</th><th>{{ __('Status') }}</th><th>{{ __('Prepared by') }}</th><th>{{ __('Approved by') }}</th><th>{{ __('Voucher') }}</th><th class="text-end">{{ __('To pay') }}</th></tr></thead>
    <tbody>
    @forelse ($runs as $r)
        <tr><td><a href="{{ route('hisab.payroll.show', $r->id) }}">{{ $r->month }}{{ $r->run_no > 1 ? ' ('.$r->run_no.')' : '' }}</a></td><td>{{ __(ucfirst(strtolower($r->status))) }}</td><td>{{ $r->prepared_by }}</td><td>{{ $r->approved_by }}</td>
            <td>{{ $r->payment_no ?? $r->accrual_no }}</td><td class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($r->total ?? '0') }}</td></tr>
    @empty
        <tr><td colspan="6">{{ __('No salary runs yet.') }} <a href="{{ route('hisab.setup.employees') }}">{{ __('Employees') }}</a> · <a href="{{ route('hisab.setup.pay-components') }}">{{ __('Pay components') }}</a></td></tr>
    @endforelse
    </tbody>
</table>
</div>
@include('hisab::pages', ['rows' => $runs])
