<form method="get" class="row" data-manual="accounts-date">
    <div class="col-auto"><label class="form-label" for="as_of">{{ __('Balance on') }}</label>
        <input class="form-control" type="date" id="as_of" name="as_of" value="{{ $asOf }}"></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Show') }}</button></div>
</form>

<form method="post" action="{{ route('hisab.accounts.store') }}" class="row my-3" data-manual="accounts-add">
    @csrf
    <div class="col-auto"><label class="form-label" for="group">{{ __('New ledger under') }}</label>
        <select class="form-select" id="group" name="group" required>
            <option value=""></option>
            @foreach ($accounts->where('is_group', true)->where('is_active', true) as $g)
                <option value="{{ $g->code }}" {{ old('group') === $g->code ? 'selected' : '' }}>{{ $g->code }} {{ $g->name }}</option>
            @endforeach
        </select></div>
    <div class="col-auto"><label class="form-label" for="code">{{ __('Code') }}</label>
        <input class="form-control" id="code" name="code" value="{{ old('code') }}" maxlength="20" required></div>
    <div class="col-auto"><label class="form-label" for="name">{{ __('Name') }}</label>
        <input class="form-control" id="name" name="name" value="{{ old('name') }}" maxlength="150" required></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Add ledger') }}</button></div>
</form>

<div class="table-responsive">
<table class="table">
    <thead><tr><th>{{ __('Code') }}</th><th data-manual="accounts-name">{{ __('Name') }}</th><th class="text-end">{{ __('Balance') }}</th><th data-manual="accounts-edit">{{ __('Edit') }}</th></tr></thead>
    <tbody>
    @foreach ($accounts as $a)
        <tr class="{{ $a->is_active ? '' : 'text-muted' }}">
            <td>{{ $a->code }}</td>
            <td style="padding-left: {{ 8 + $a->depth * 18 }}px">
                @if ($a->is_group)<strong>{{ $a->name }}</strong>@else<a href="{{ route('hisab.reports', ['report' => 'ledger', 'account' => $a->code]) }}">{{ $a->name }}</a>@endif
                @unless ($a->is_active) ({{ __('off') }}) @endunless
            </td>
            <td class="text-end">{{ \SuperAdmin\Admin\Hisab\Format::money($a->balance) }}</td>
            <td><details><summary>{{ __('Edit') }}</summary>
                <form method="post" action="{{ route('hisab.accounts.update', $a->code) }}">
                    @csrf @method('put')
                    <input class="form-control" name="name" value="{{ $a->name }}" maxlength="150" required aria-label="{{ __('Name') }}">
                    <label><input type="checkbox" name="is_active" value="1" {{ $a->is_active ? 'checked' : '' }}> {{ __('Active') }}</label>
                    <button class="btn btn-primary">{{ __('Save') }}</button>
                </form>
            </details></td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
