@if ($voucher)
    <p class="alert alert-success"><a href="{{ route('hisab.vouchers.show', $voucher) }}">{{ __('Opening balances are entered already. Open the voucher') }}</a></p>
@else
<form method="post" action="{{ route('hisab.opening.store') }}">@csrf
    <div class="row">@include('hisab::field', ['name' => 'date', 'label' => __('Date'), 'type' => 'date', 'required' => true, 'value' => $date])</div>
    <p class="text-muted">{{ __('What is missing on one side goes to the general fund or to retained earnings.') }} <a href="{{ route('hisab.import') }}">{{ __('Import them from Excel') }}</a></p>
    <div class="table-responsive">
    <table class="table">
        <thead><tr><th>{{ __('Ledger') }}</th><th>{{ __('Party') }}</th><th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th></tr></thead>
        <tbody data-manual="opening-rows">
        @php($i = 0)
        @foreach ($plain as $a)
            <tr><td>{{ $a->code }} {{ $a->name }}<input type="hidden" name="rows[{{ $i }}][code]" value="{{ $a->code }}"></td><td></td>
                <td><input class="form-control" inputmode="decimal" name="rows[{{ $i }}][debit]" value="{{ old("rows.$i.debit") }}" aria-label="{{ $a->name }}: {{ __('Debit') }}"></td>
                <td><input class="form-control" inputmode="decimal" name="rows[{{ $i }}][credit]" value="{{ old("rows.$i.credit") }}" aria-label="{{ $a->name }}: {{ __('Credit') }}"></td></tr>
            @php($i++)
        @endforeach
        </tbody>
        @if ($control->isNotEmpty() && $parties->isNotEmpty())
        <tbody data-manual="opening-parties">
        <tr><th colspan="4">{{ __('What parties owe you, and what you owe them') }}</th></tr>
        @for ($n = 0; $n < 10; $n++, $i++)
            <tr><td><select class="form-select" name="rows[{{ $i }}][code]" aria-label="{{ __('Ledger') }}"><option value=""></option>@foreach ($control as $code => $name)<option value="{{ $code }}" {{ (string) old("rows.$i.code") === (string) $code ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></td>
                <td><select class="form-select" name="rows[{{ $i }}][party]" aria-label="{{ __('Party') }}"><option value=""></option>@foreach ($parties as $code => $name)<option value="{{ $code }}" {{ (string) old("rows.$i.party") === (string) $code ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></td>
                <td><input class="form-control" inputmode="decimal" name="rows[{{ $i }}][debit]" value="{{ old("rows.$i.debit") }}" aria-label="{{ __('Debit') }}"></td>
                <td><input class="form-control" inputmode="decimal" name="rows[{{ $i }}][credit]" value="{{ old("rows.$i.credit") }}" aria-label="{{ __('Credit') }}"></td></tr>
        @endfor
        </tbody>
        @endif
    </table>
    </div>
    <button class="btn btn-primary" data-manual="opening-save">{{ __('Submit for approval') }}</button>
</form>
@endif
