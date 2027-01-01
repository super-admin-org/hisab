<form method="get" class="row">
    @if (in_array('account', $chooses, true))
        <div class="col-auto" data-manual="report-account"><label class="form-label" for="account">{{ __('Ledger') }}</label>
            <select class="form-select" id="account" name="account">
                @foreach ($ledgers as $code => $label)
                    <option value="{{ $code }}" {{ $account === (string) $code ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select></div>
    @endif
    @if (in_array('party', $chooses, true))
        <div class="col-auto" data-manual="report-party"><label class="form-label" for="party">{{ __('Party') }}</label>
            <select class="form-select" id="party" name="party">
                @foreach ($parties as $id => $label)
                    <option value="{{ $id }}" {{ $party === (string) $id ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select></div>
    @endif
    @if (in_array('range', $chooses, true))
        <div class="col-auto" data-manual="report-dates"><label class="form-label" for="from">{{ __('From') }}</label><input class="form-control" type="date" id="from" name="from" value="{{ $from }}"></div>
        <div class="col-auto"><label class="form-label" for="to">{{ __('To') }}</label><input class="form-control" type="date" id="to" name="to" value="{{ $to }}"></div>
    @else
        <div class="col-auto" data-manual="report-day"><label class="form-label" for="to">{{ __('On') }}</label><input class="form-control" type="date" id="to" name="to" value="{{ $to }}"></div>
    @endif
    <div class="col-auto"><button class="btn btn-primary">{{ __('Show') }}</button></div>
    @if ($table)
        <div class="col-auto" data-manual="report-take">
            <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['print' => 1]) }}" target="_blank" rel="noopener">{{ __('Print') }}</a>
            @if (\SuperAdmin\Admin\Hisab\Pdf::available())<a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['pdf' => 1]) }}" download>PDF</a>@endif
            <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" download>Excel</a>
            <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" download>CSV</a>
        </div>
    @endif
</form>

@if ($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
@elseif ($table)
    <div class="table-responsive my-3" data-manual="report-{{ $report }}">
        @include('hisab::table', ['about' => null, 'links' => in_array('range', $chooses, true) ? ['from' => $from, 'to' => $to] : ['to' => $to]])
    </div>
@endif
