@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
<form method="post" action="{{ route('hisab.dues.run') }}" class="row" data-manual="dues-run">@csrf
    @include('hisab::field', ['name' => 'month', 'label' => __('Month, like 2026-08'), 'type' => 'month', 'required' => true, 'value' => now()->format('Y-m')])
    <div class="col-auto"><button class="btn btn-primary">{{ __('Make the dues of this month') }}</button></div>
    @if (! $plans)<div class="col-auto">{{ __('First say who owes what each month:') }} <a href="{{ route('hisab.setup.plans') }}">{{ __('Plans of dues') }}</a></div>@endif
</form>
<form method="get" class="row" data-manual="dues-filter">
    @include('hisab::field', ['name' => 'status', 'label' => __('Status'), 'type' => 'select', 'required' => true, 'value' => $status,
        'options' => ['DUE' => __('Still due'), 'PAID' => __('Paid'), 'WAIVED' => __('Waived'), 'CANCELLED' => __('Cancelled'), 'ALL' => __('All')]])
    @include('hisab::field', ['name' => 'party', 'label' => __('Party'), 'type' => 'select', 'options' => $parties, 'value' => $filter['party'] ?? null])
    <div class="col-auto"><button class="btn btn-light">{{ __('Show') }}</button></div>
</form>
<div class="table-responsive">
<table class="table">
    <thead><tr><th>{{ __('Month') }}</th><th>{{ __('Party') }}</th><th>{{ __('For') }}</th><th>{{ __('Due on') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Amount') }}</th><th class="text-end">{{ __('Due') }}</th><th data-manual="dues-act"></th></tr></thead>
    <tbody>
    @forelse ($dues as $d)
        @php($due = \SuperAdmin\Admin\Hisab\Billing::due($d))
        <tr><td>{{ $d->month }}@if (isset($booked[$d->id]))<br><small><a href="{{ route('hisab.vouchers.show', $booked[$d->id]->journal_entry_id) }}">{{ $booked[$d->id]->voucher_no }}</a></small>@endif</td><td>{{ $d->code }} {{ $d->name }}</td><td>{{ $d->head }}</td><td class="text-nowrap">{{ $d->due_date }}</td>
            <td>{{ __(ucfirst(strtolower($d->status))) }}@if ($d->waive_reason)<br><small>{{ $d->waive_reason }}</small>@endif</td><td class="text-end">{{ $m($d->amount) }}</td><td class="text-end">{{ $d->status === 'CANCELLED' ? '' : $m($due) }}</td>
            <td>@if (in_array($d->status, ['OPEN', 'PARTIAL'], true))
                <a href="{{ route('hisab.entries.create', ['kind' => 'INCOME', 'head' => $d->template_id, 'party' => $d->party_id, 'amount' => \OpenHisab\Support\Money::out($due), 'month' => $d->month]) }}">{{ __('Receive') }}</a>
                <details><summary>{{ __('Waive or cancel') }}</summary>
                    <form method="post" action="{{ route('hisab.dues.act', [$d->id, 'waive']) }}">@csrf
                        <input class="form-control" name="amount" value="{{ \OpenHisab\Support\Money::out($due) }}" required aria-label="{{ __('Amount') }}"><input class="form-control" name="reason" maxlength="200" required placeholder="{{ __('Reason') }}" aria-label="{{ __('Reason') }}">
                        <button class="btn btn-light">{{ __('Waive') }}</button></form>
                    <form method="post" action="{{ route('hisab.dues.act', [$d->id, 'cancel']) }}">@csrf<button class="btn btn-light">{{ __('Cancel this due') }}</button></form>
                </details>@endif</td></tr>
    @empty
        <tr><td colspan="8">{{ __('No dues here.') }}</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@include('hisab::pages', ['rows' => $dues])
