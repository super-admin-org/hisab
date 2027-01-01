@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
<form method="get" class="row" data-manual="budget-choose">
    @include('hisab::field', ['name' => 'year', 'label' => __('Fiscal year'), 'type' => 'select', 'required' => true, 'options' => $years, 'value' => $year->id])
    @include('hisab::field', ['name' => 'account', 'label' => __('Ledger'), 'type' => 'select', 'options' => $ledgers, 'value' => $account])
    <div class="col-auto"><button class="btn btn-light">{{ __('Choose') }}</button></div>
</form>
@if ($account)
    <form method="post" action="{{ route('hisab.budget.store') }}" data-manual="budget-amounts">@csrf
        <input type="hidden" name="year" value="{{ $year->id }}"><input type="hidden" name="account" value="{{ $account }}">
        <h3>{{ $ledgers[$account] }}</h3>
        <div class="row">
            @include('hisab::field', ['name' => 'amounts[0]', 'label' => __('For the whole year'), 'type' => 'money', 'value' => $amounts[0] ?? null])
            <div class="col-auto">{{ __('or for each month:') }}</div>
            @foreach ($months as $n => $month)@include('hisab::field', ['name' => "amounts[$n]", 'label' => $month, 'type' => 'money', 'value' => $amounts[$n] ?? null])@endforeach
        </div>
        <button class="btn btn-primary">{{ __('Save') }}</button>
    </form>
@endif
<h3>{{ __('Budget of :year', ['year' => $year->code]) }}@if ($budget): {{ $budget->status === 'APPROVED' ? __('Approved') : __('Draft') }}@endif</h3>
<table class="table">
    <thead><tr><th>{{ __('Ledger') }}</th><th class="text-end">{{ __('Year') }}</th></tr></thead>
    <tbody>
    @forelse ($totals as $id => $total)
        <tr><td><a href="{{ route('hisab.budget', ['year' => $year->id, 'account' => $id]) }}">{{ $ledgers[$id] ?? '#'.$id }}</a></td><td class="text-end">{{ $m($total) }}</td></tr>
    @empty
        <tr><td colspan="2">{{ __('This year has no budget.') }}</td></tr>
    @endforelse
    </tbody>
</table>
<div class="row">
    <a href="{{ route('hisab.reports', 'budget') }}">{{ __('Budget and actual') }}</a>
    @if ($budget && $budget->status === 'DRAFT')
        @if ($mayApprove)<form method="post" action="{{ route('hisab.approvals.budget', $year->id) }}">@csrf<button class="btn btn-primary" data-manual="budget-approve">{{ __('Approve') }}</button></form>
        @else<p>{{ __('Another user must approve this.') }}</p>@endif
    @endif
</div>
