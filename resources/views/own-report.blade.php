<form method="get" class="row">
    <div class="col-auto" data-manual="own-dates"><label class="form-label" for="from">{{ __('From') }}</label><input class="form-control" type="date" id="from" name="from" value="{{ $from }}"></div>
    <div class="col-auto"><label class="form-label" for="to">{{ __('To') }}</label><input class="form-control" type="date" id="to" name="to" value="{{ $to }}"></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Show') }}</button></div>
    @if ($d)
        <div class="col-auto" data-manual="own-take">
            <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['print' => 1]) }}" target="_blank" rel="noopener">{{ __('Print') }}</a>
            @if (\SuperAdmin\Admin\Hisab\Pdf::available())<a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['pdf' => 1]) }}" download>PDF</a>@endif
            <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" download>Excel</a>
            <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" download>CSV</a>
        </div>
    @endif
</form>
@if ($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
@else
    <div class="table-responsive" data-manual="own-report">@include('hisab::document', ['links' => ['from' => $from, 'to' => $to]])</div>
@endif
