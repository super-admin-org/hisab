<form method="post" action="{{ route('hisab.bank.store') }}" class="row" data-manual="bank-new">@csrf
    @include('hisab::field', ['name' => 'account_id', 'label' => __('Bank account'), 'type' => 'select', 'required' => true, 'options' => $accounts, 'value' => $accounts->keys()->first()])
    @include('hisab::field', ['name' => 'date', 'label' => __('Date of the bank statement'), 'type' => 'date', 'required' => true, 'value' => now()->subMonthNoOverflow()->endOfMonth()->toDateString()])
    @include('hisab::field', ['name' => 'balance', 'label' => __('Balance on the statement'), 'type' => 'money', 'required' => true])
    <div class="col-auto"><button class="btn btn-primary">{{ __('Start') }}</button></div>
</form>
<div class="table-responsive">
<table class="table">
    <thead><tr><th data-manual="bank-open">{{ __('Date') }}</th><th>{{ __('Bank account') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Balance on the statement') }}</th></tr></thead>
    <tbody>
    @forelse ($list as $r)
        <tr><td><a href="{{ route('hisab.bank.show', $r->id) }}">{{ $r->statement_date }}</a></td><td>{{ $r->code }} {{ $r->name }}</td><td>{{ __(ucfirst(strtolower($r->status))) }}</td><td class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($r->statement_balance) }}</td></tr>
    @empty
        <tr><td colspan="4">{{ __('No reconciliations yet.') }}</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@include('hisab::pages', ['rows' => $list])
