<form method="post" action="{{ route('hisab.vouchers.store') }}">
    @csrf
    <div class="row">
        <div class="col-auto" data-manual="voucher-type"><label class="form-label" for="type">{{ __('Type') }}</label>
            <select class="form-select" id="type" name="type">
                @foreach ($types as $code => $name)
                    <option value="{{ $code }}" {{ old('type', 'JV') === $code ? 'selected' : '' }}>{{ $code }} {{ $name }}</option>
                @endforeach
            </select></div>
        <div class="col-auto" data-manual="voucher-date"><label class="form-label" for="date">{{ __('Date') }}</label>
            <input class="form-control" type="date" id="date" name="date" value="{{ old('date', now()->toDateString()) }}" required></div>
        <div class="col" data-manual="voucher-narration"><label class="form-label" for="narration">{{ __('Narration') }}</label>
            <input class="form-control" id="narration" name="narration" value="{{ old('narration') }}" maxlength="500" required></div>
        <div class="col-auto"><label class="form-label" for="reference">{{ __('Reference') }}</label>
            <input class="form-control" id="reference" name="reference" value="{{ old('reference') }}" maxlength="60"></div>
    </div>
    <div class="table-responsive my-3" data-manual="voucher-lines">
    <table class="table">
        <thead><tr>
            <th>{{ __('Ledger') }}</th><th>{{ __('Debit') }}</th><th>{{ __('Credit') }}</th>
            @foreach ($dimensions as $key => $options)<th>{{ __(ucfirst(str_replace('_', ' ', $key))) }}</th>@endforeach
            <th>{{ __('Note') }}</th>
        </tr></thead>
        <tbody>
        @for ($i = 0; $i < $count; $i++)
            <tr>
                <td><select class="form-select" name="lines[{{ $i }}][account]" aria-label="{{ __('Ledger') }}">
                    <option value=""></option>
                    @foreach ($ledgers as $code => $label)
                        <option value="{{ $code }}" {{ (string) old("lines.$i.account") === (string) $code ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select></td>
                <td><input class="form-control" inputmode="decimal" name="lines[{{ $i }}][debit]" value="{{ old("lines.$i.debit") }}" aria-label="{{ __('Debit') }}"></td>
                <td><input class="form-control" inputmode="decimal" name="lines[{{ $i }}][credit]" value="{{ old("lines.$i.credit") }}" aria-label="{{ __('Credit') }}"></td>
                @foreach ($dimensions as $key => $options)
                    <td><select class="form-select" name="lines[{{ $i }}][{{ $key }}]" aria-label="{{ __(ucfirst(str_replace('_', ' ', $key))) }}">
                        <option value=""></option>
                        @foreach ($options as $code => $label)
                            <option value="{{ $code }}" {{ (string) old("lines.$i.$key") === (string) $code ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select></td>
                @endforeach
                <td><input class="form-control" name="lines[{{ $i }}][narration]" value="{{ old("lines.$i.narration") }}" maxlength="300" aria-label="{{ __('Note') }}"></td>
            </tr>
        @endfor
        </tbody>
    </table>
    </div>
    <button class="btn btn-primary" data-manual="voucher-submit">{{ __('Submit for approval') }}</button>
    <a data-manual="voucher-more-lines" href="{{ route('hisab.vouchers.create', ['lines' => 30]) }}">{{ __('Start again with 30 lines') }}</a>
</form>
