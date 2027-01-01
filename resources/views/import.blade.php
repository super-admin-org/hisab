<form method="post" action="{{ route('hisab.import.check') }}" enctype="multipart/form-data" class="row" data-manual="import-file">@csrf
    @include('hisab::field', ['name' => 'kind', 'label' => __('What is in the file?'), 'type' => 'select', 'required' => true, 'options' => $kinds, 'value' => $kind ?? 'parties'])
    @include('hisab::field', ['name' => 'date', 'label' => __('Date (opening balances only)'), 'type' => 'date', 'value' => $date])
    <div class="col-auto"><label class="form-label" for="file">{{ __('CSV file') }}</label><input class="form-control" type="file" id="file" name="file" accept=".csv,text/csv" required></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Check the file') }}</button></div>
</form>
@if ($rows === null)
    <table class="table" data-manual="import-columns">
        <thead><tr><th>{{ __('List') }}</th><th>{{ __('Columns of the first line (* must be filled)') }}</th><th></th></tr></thead>
        <tbody>
        @foreach ($kinds as $k => $label)
            <tr><td>{{ $label }}</td><td>{{ implode(', ', $columns[$k]) }}</td><td><a href="{{ route('hisab.import', ['template' => $k]) }}" download>{{ __('Empty file') }}</a></td></tr>
        @endforeach
        </tbody>
    </table>
@else
    <div data-manual="import-result">
    <p>{{ __(':count rows, :bad with errors.', ['count' => count($rows), 'bad' => $bad]) }}</p>
    @if ($bad === 0)
        <form method="post" action="{{ route('hisab.import.commit') }}">@csrf
            <input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="csv" value="{{ $csv }}">
            <button class="btn btn-primary">{{ __('Import these rows') }}</button></form>
    @endif
    </div>
    <div class="table-responsive">
    <table class="table">
        <thead><tr><th>#</th>@foreach (array_keys($rows[0]['data']) as $c)<th>{{ $c }}</th>@endforeach<th>{{ __('Errors') }}</th></tr></thead>
        <tbody>
        @foreach (array_slice($bad > 0 ? array_filter($rows, fn ($r) => $r['errors'] !== []) : $rows, 0, 200, true) as $n => $r)
            <tr><td>{{ $n + 2 }}</td>@foreach ($r['data'] as $cell)<td>{{ $cell }}</td>@endforeach<td>{{ implode(' ', $r['errors']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    </div>
@endif
