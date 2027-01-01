<form method="get" class="row">
    <div class="col-auto" data-manual="status-filter"><label class="form-label" for="status">{{ __('Status') }}</label>
        <select class="form-select" id="status" name="status">
            <option value="">{{ __('All') }}</option>
            @foreach (['SUBMITTED', 'POSTED', 'REVERSED', 'CANCELLED'] as $s)
                <option value="{{ $s }}" {{ $status === $s ? 'selected' : '' }}>{{ __(ucfirst(strtolower($s))) }}</option>
            @endforeach
        </select></div>
    <div class="col-auto"><button class="btn btn-light">{{ __('Show') }}</button></div>
    <div class="col-auto"><a class="btn btn-primary" data-manual="new-voucher" href="{{ route('hisab.vouchers.create') }}">{{ __('New voucher') }}</a></div>
</form>
<div class="table-responsive">
<table class="table">
    <thead><tr><th>{{ __('Date') }}</th><th data-manual="voucher-number">{{ __('Number') }}</th><th>{{ __('Type') }}</th><th>{{ __('Narration') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Amount') }}</th></tr></thead>
    <tbody>
    @forelse ($vouchers as $v)
        <tr>
            <td class="text-nowrap">{{ $v->voucher_date }}</td>
            <td><a href="{{ route('hisab.vouchers.show', $v->id) }}">{{ $v->voucher_no ?? __('Not posted') }}</a></td>
            <td>{{ $v->type }}</td><td>{{ $v->narration }}</td>
            <td>{{ __(ucfirst(strtolower($v->status))) }}</td>
            <td class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($v->total) }}</td>
        </tr>
    @empty
        <tr><td colspan="6">{{ __('No vouchers yet.') }}</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@if ($vouchers->hasPages())
    <p>
        @if ($vouchers->previousPageUrl())<a href="{{ $vouchers->previousPageUrl() }}">{{ __('Newer') }}</a>@endif
        {{ __('Page :page of :last', ['page' => $vouchers->currentPage(), 'last' => $vouchers->lastPage()]) }}
        @if ($vouchers->nextPageUrl())<a href="{{ $vouchers->nextPageUrl() }}">{{ __('Older') }}</a>@endif
    </p>
@endif
