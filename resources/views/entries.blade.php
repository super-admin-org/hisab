<div class="row" data-manual="entries-new">
    @foreach ($kinds as $kind => $label)
        <a class="btn btn-primary" href="{{ route('hisab.entries.create', ['kind' => $kind]) }}">+ {{ $label }}</a>
    @endforeach
</div>
<form method="get" class="row" data-manual="entries-filter">
    @include('hisab::field', ['name' => 'from', 'label' => __('From'), 'type' => 'date', 'value' => $filter['from'] ?? null])
    @include('hisab::field', ['name' => 'to', 'label' => __('To'), 'type' => 'date', 'value' => $filter['to'] ?? null])
    @include('hisab::field', ['name' => 'status', 'label' => __('Status'), 'type' => 'select', 'value' => $filter['status'] ?? null,
        'options' => ['SUBMITTED' => __('Submitted'), 'RETURNED' => __('Returned'), 'POSTED' => __('Posted'), 'REVERSED' => __('Reversed'), 'CANCELLED' => __('Cancelled')]])
    @include('hisab::field', ['name' => 'head', 'label' => __('Head'), 'type' => 'select', 'value' => $filter['head'] ?? null, 'options' => $heads])
    @include('hisab::field', ['name' => 'party', 'label' => __('Party'), 'type' => 'select', 'value' => $filter['party'] ?? null, 'options' => $parties])
    @include('hisab::field', ['name' => 'q', 'label' => __('Words or number'), 'type' => 'text', 'value' => $filter['q'] ?? null])
    <div class="col-auto"><button class="btn btn-light">{{ __('Show') }}</button></div>
</form>
<div class="table-responsive">
<table class="table">
    <thead><tr><th>{{ __('Date') }}</th><th data-manual="entries-number">{{ __('Number') }}</th><th>{{ __('Head') }}</th><th>{{ __('Party') }}</th><th>{{ __('Narration') }}</th><th>{{ __('Receipt') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Amount') }}</th></tr></thead>
    <tbody>
    @forelse ($entries as $e)
        <tr>
            <td class="text-nowrap">{{ $e->entry_date }}</td>
            <td><a href="{{ route('hisab.entries.show', $e->id) }}">{{ $e->voucher_no ?? '#'.$e->id }}</a></td>
            <td>{{ $e->head ?? $kinds[$e->kind] ?? $e->kind }}</td><td>{{ $e->party }}</td><td>{{ $e->narration }}</td>
            <td>@if ($e->receipt_id)<a href="{{ route('hisab.receipts.show', $e->receipt_id) }}" target="_blank" rel="noopener">{{ $e->receipt_no }}</a>@endif</td>
            <td>{{ __(ucfirst(strtolower($e->status))) }}</td>
            <td class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($e->amount) }}</td>
        </tr>
    @empty
        <tr><td colspan="8">{{ __('No entries yet.') }}</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@include('hisab::pages', ['rows' => $entries])
