<form method="post" action="{{ route('hisab.years.store') }}" class="row" data-manual="years-new">
    @csrf
    <div class="col-auto"><label class="form-label" for="code">{{ __('New year') }}</label>
        <input class="form-control" id="code" name="code" value="{{ old('code') }}" placeholder="2027-28" maxlength="10" required></div>
    <div class="col-auto"><label class="form-label" for="start_date">{{ __('First day') }}</label>
        <input class="form-control" type="date" id="start_date" name="start_date" value="{{ old('start_date') }}" required></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Open year') }}</button></div>
</form>
<p class="text-muted">{{ __('Soft lock: the screens refuse new postings, code may override it. Period 0 holds the opening voucher, 13 the year-end adjustments.') }}</p>
@foreach ($years as $y)
    <h3>{{ $y->code }}</h3>
    <div class="table-responsive">
    <table class="table">
        <thead><tr><th>{{ __('Period') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th data-manual="years-state">{{ __('State') }}</th></tr></thead>
        <tbody>
        @foreach ($periods[$y->id] ?? [] as $p)
            <tr><td>{{ $p->period_no }}</td><td>{{ $p->start_date }}</td><td>{{ $p->end_date }}</td>
                <td><form method="post" action="{{ route('hisab.years.lock', [$y->code, $p->period_no]) }}" style="display: flex; gap: 8px">
                    @csrf
                    <select class="form-select" name="level" aria-label="{{ __('State') }}" style="width: auto">
                        @foreach (['OPEN' => __('Open'), 'SOFT_LOCK' => __('Soft lock'), 'LOCKED' => __('Locked')] as $level => $label)
                            <option value="{{ $level }}" {{ $p->status === $level ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-light">{{ __('Save') }}</button>
                </form></td></tr>
        @endforeach
        </tbody>
    </table>
    </div>
@endforeach
