@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
<h3>{{ __('Entries') }}</h3>
<div class="table-responsive" data-manual="approvals-entries">
<table class="table">
    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Number') }}</th><th>{{ __('Head') }}</th><th>{{ __('Party') }}</th><th>{{ __('Narration') }}</th><th>{{ __('Entered by') }}</th><th class="text-end">{{ __('Amount') }}</th><th></th></tr></thead>
    <tbody>
    @forelse ($entries as $e)
        <tr><td class="text-nowrap">{{ $e->entry_date }}</td><td><a href="{{ route('hisab.entries.show', $e->id) }}">#{{ $e->id }}</a></td><td>{{ $e->head ?? $kinds[$e->kind] }}</td><td>{{ $e->party }}</td>
            <td>{{ $e->narration }}@foreach ($e->warnings === null ? [] : json_decode($e->warnings, true) as $text)<br><small>⚠ {{ $text }}</small>@endforeach</td>
            <td>{{ $e->created_by }}</td><td class="text-end">{{ $m($e->amount) }}</td>
            <td>@if ($self || $e->created_by !== $actor)<form method="post" action="{{ route('hisab.approvals.entry', [$e->id, 'approve']) }}">@csrf<input type="hidden" name="list" value="1"><button class="btn btn-primary">{{ __('Approve') }}</button></form>@else{{ __('Yours') }}@endif</td></tr>
    @empty
        <tr><td colspan="8">{{ __('Nothing waits here.') }}</td></tr>
    @endforelse
    </tbody>
</table>
</div>
<div data-manual="approvals-other">
    <h3>{{ __('Other work') }}</h3>
    <ul>
        @foreach ($runs as $r)<li><a href="{{ route('hisab.payroll.show', $r->id) }}">{{ __('Salaries of :month', ['month' => $r->month]) }}</a>: {{ $m($r->total ?? '0') }}</li>@endforeach
        @foreach ($budgets as $b)<li><a href="{{ route('hisab.budget', ['year' => $b->id]) }}">{{ __('Budget of :year', ['year' => $b->code]) }}</a></li>@endforeach
        <li><a href="{{ route('hisab.vouchers', ['status' => 'SUBMITTED']) }}">{{ __('Vouchers that wait for approval') }}</a>: {{ $vouchers }}</li>
    </ul>
</div>
