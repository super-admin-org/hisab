@php($f = \SuperAdmin\Admin\Hisab\Format::class)
<table class="table" data-manual="entry-facts">
    <tbody>
        <tr><th>{{ __('Status') }}</th><td>{{ __(ucfirst(strtolower($e->status))) }}</td><th>{{ __('Kind') }}</th><td>{{ $e->head ?? $kinds[$e->kind] ?? $e->kind }}</td></tr>
        <tr><th>{{ __('Date') }}</th><td>{{ $e->entry_date }}</td><th>{{ __('Amount') }}</th><td><strong>{{ $f::money($e->amount) }}</strong><br>{{ $f::words($e->amount) }}</td></tr>
        <tr><th>{{ __('Narration') }}</th><td>{{ $e->narration }}</td><th>{{ __('Party') }}</th><td>{{ $e->party }}</td></tr>
        @foreach ($names as $label => $name)<tr><th>{{ $label }}</th><td colspan="3">{{ $name }}</td></tr>@endforeach
        @foreach (array_filter([__('Month of the bill') => $e->bill_month, __('Cheque number') => $e->instrument_no, __('Reference') => $e->reference] + $custom) as $label => $value)
            <tr><th>{{ $label }}</th><td colspan="3">{{ $value }}</td></tr>
        @endforeach
        <tr><th>{{ __('Entered by') }}</th><td>{{ $e->created_by }}</td><th>{{ __('Approved by') }}</th><td>{{ $e->approved_by }}</td></tr>
        @if ($e->journal_entry_id)<tr><th>{{ __('Voucher') }}</th><td colspan="3"><a href="{{ route('hisab.vouchers.show', $e->journal_entry_id) }}">{{ $e->voucher_no }}</a></td></tr>@endif
        @if ($e->receipt_id)<tr><th>{{ __('Receipt') }}</th><td colspan="3"><a data-manual="entry-receipt" href="{{ route('hisab.receipts.show', $e->receipt_id) }}" target="_blank" rel="noopener">{{ $e->receipt_no }}</a></td></tr>@endif
        @if ($e->return_comment)<tr><th>{{ __('Sent back') }}</th><td colspan="3">{{ $e->return_comment }}</td></tr>@endif
        @if ($e->status === 'REVERSED')<tr><th>{{ __('Cancelled') }}</th><td colspan="3">{{ $e->reverse_reason }} · {{ $e->reversed_by }} · {{ $e->reversal_no }}</td></tr>@endif
        @if ($e->replaces_id)<tr><th>{{ __('Corrects') }}</th><td colspan="3"><a href="{{ route('hisab.entries.show', $e->replaces_id) }}">{{ __('Open the old entry') }}</a></td></tr>@endif
        @if ($replacedBy)<tr><th>{{ __('Corrected by') }}</th><td colspan="3"><a href="{{ route('hisab.entries.show', $replacedBy) }}">{{ __('Open the new entry') }}</a></td></tr>@endif
    </tbody>
</table>
@foreach ($warnings as $text)<p class="text-muted">⚠ {{ $text }}</p>@endforeach
@if ($files->isNotEmpty())
    <p>{{ __('Files') }}: @foreach ($files as $file)<a href="{{ route('hisab.entries.file', [$e->id, $file->id]) }}">{{ $file->name }}</a> ({{ max(1, (int) round($file->size / 1024)) }} KB) @endforeach</p>
@endif

@if (in_array($e->status, ['SUBMITTED', 'RETURNED'], true))
    <div class="row">
        @if ($e->status === 'SUBMITTED' && $mayApprove)
            <form method="post" action="{{ route('hisab.approvals.entry', [$e->id, 'approve']) }}">@csrf<button class="btn btn-primary" data-manual="entry-approve">{{ __('Approve and post') }}</button></form>
            <form method="post" class="row" style="margin: 0" action="{{ route('hisab.approvals.entry', [$e->id, 'return']) }}" data-manual="entry-return">@csrf
                <input class="form-control" name="text" maxlength="300" required placeholder="{{ __('What is wrong?') }}" aria-label="{{ __('What is wrong?') }}"><button class="btn btn-light">{{ __('Send back') }}</button></form>
        @elseif ($e->status === 'SUBMITTED')
            <p class="col-auto">{{ __('Another user must approve this.') }}</p>
        @endif
        <a class="btn btn-light" data-manual="entry-change" href="{{ route('hisab.entries.edit', $e->id) }}">{{ __('Change') }}</a>
        <form method="post" action="{{ route('hisab.entries.discard', $e->id) }}">@csrf @method('delete')<button class="btn btn-light">{{ __('Cancel entry') }}</button></form>
    </div>
@elseif ($e->status === 'POSTED')
    <form method="post" class="row" action="{{ route('hisab.approvals.entry', [$e->id, 'cancel']) }}" data-manual="entry-undo">@csrf
        @include('hisab::field', ['name' => 'text', 'label' => __('Why cancel it?'), 'type' => 'text', 'required' => true])
        <div class="col-auto"><button class="btn btn-light">{{ __('Cancel entry') }}</button></div></form>
@elseif ($e->status === 'REVERSED' && ! $replacedBy)
    <a class="btn btn-primary" data-manual="entry-correct" href="{{ route('hisab.entries.create', ['replaces' => $e->id]) }}">{{ __('Enter a corrected copy') }}</a>
@endif
