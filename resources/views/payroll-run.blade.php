<p data-manual="run-state">{{ __('Status') }}: <strong>{{ __(ucfirst(strtolower($run->status))) }}</strong> · {{ __('Prepared by') }}: {{ $run->prepared_by }}@if ($run->approved_by) · {{ __('Approved by') }}: {{ $run->approved_by }}@endif
    @if ($run->accrual_entry_id) · {{ __('Booked') }}: <a href="{{ route('hisab.vouchers.show', $run->accrual_entry_id) }}">{{ $run->accrual_no }}</a>@endif
    @if ($run->payment_entry_id) · {{ __('Paid') }}: <a href="{{ route('hisab.vouchers.show', $run->payment_entry_id) }}">{{ $run->payment_no }}</a>@endif
    · <a href="{{ route('hisab.payroll.show', [$run->id, 'print' => 1]) }}" target="_blank" rel="noopener">{{ __('Print') }}</a></p>
@if ($run->return_comment)<p class="alert alert-danger">{{ $run->return_comment }}</p>@endif
@if ($run->status === 'DRAFT')
    <form method="post" action="{{ route('hisab.payroll.update', $run->id) }}">@csrf @method('put')
        <div class="table-responsive" data-manual="run-amounts">@include('hisab::payroll-sheet', ['edit' => true])</div>
        <div class="row">
            @if ($others->isNotEmpty())@include('hisab::field', ['name' => 'add', 'label' => __('Add an employee'), 'type' => 'select', 'options' => $others])@endif
            <div class="col-auto"><button class="btn btn-light" data-manual="run-save">{{ __('Save amounts') }}</button></div>
        </div>
    </form>
@else
    <div class="table-responsive">@include('hisab::payroll-sheet', ['edit' => false])</div>
@endif
<div class="row">
    @if ($run->status === 'DRAFT')
        <form method="post" action="{{ route('hisab.payroll.act', [$run->id, 'submit']) }}">@csrf<button class="btn btn-primary" data-manual="run-submit">{{ __('Send for approval') }}</button></form>
        <form method="post" action="{{ route('hisab.payroll.act', [$run->id, 'discard']) }}">@csrf<button class="btn btn-light">{{ __('Cancel this run') }}</button></form>
    @elseif ($run->status === 'SUBMITTED' && $mayApprove)
        <form method="post" action="{{ route('hisab.approvals.payroll', [$run->id, 'approve']) }}">@csrf<button class="btn btn-primary" data-manual="run-approve">{{ __('Approve') }}</button></form>
        <form method="post" class="row" style="margin: 0" action="{{ route('hisab.approvals.payroll', [$run->id, 'return']) }}">@csrf
            <input class="form-control" name="text" maxlength="300" required placeholder="{{ __('What is wrong?') }}" aria-label="{{ __('What is wrong?') }}"><button class="btn btn-light">{{ __('Send back') }}</button></form>
    @elseif ($run->status === 'SUBMITTED')
        <p>{{ __('Another user must approve this.') }}</p>
    @elseif ($run->status === 'APPROVED' && $run->mode === 'ACCRUE')
        <form method="post" action="{{ route('hisab.payroll.act', [$run->id, 'book']) }}">@csrf<button class="btn btn-primary" data-manual="run-book">{{ __('Book as salaries to pay') }}</button></form>
    @elseif (in_array($run->status, ['APPROVED', 'ACCRUED'], true))
        <form method="post" class="row" style="margin: 0" action="{{ route('hisab.payroll.act', [$run->id, 'pay']) }}" data-manual="run-pay">@csrf
            @include('hisab::field', ['name' => 'date', 'label' => __('Paid on'), 'type' => 'date', 'required' => true, 'value' => now()->toDateString()])
            @include('hisab::field', ['name' => 'money_account_id', 'label' => __('Paid from'), 'type' => 'select', 'required' => true, 'options' => $money, 'value' => $run->money_account_id])
            @include('hisab::field', ['name' => 'instrument_no', 'label' => __('Cheque number'), 'type' => 'text'])
            <div class="col-auto"><button class="btn btn-primary">{{ __('Record the payment') }}</button></div></form>
    @endif
</div>
@if (in_array($run->status, ['APPROVED', 'ACCRUED', 'PAID'], true))
    <form method="post" class="row" action="{{ route('hisab.approvals.payroll', [$run->id, 'cancel']) }}" data-manual="run-cancel">@csrf
        @include('hisab::field', ['name' => 'text', 'label' => __('Why cancel it?'), 'type' => 'text', 'required' => true])
        <div class="col-auto"><button class="btn btn-light">{{ __('Cancel this run') }}</button></div></form>
@endif
