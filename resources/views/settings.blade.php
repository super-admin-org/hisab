<form method="post" action="{{ route('hisab.settings.update') }}" enctype="multipart/form-data">@csrf @method('put')
    @foreach ([['data-manual="settings-paper"', __('Receipts and prints'), ['address', 'phone', 'signatures', 'grouping', 'digits', 'statement_layout']], ['data-manual="settings-rules"', __('Rules for entries'), ['entry_approval', 'self_approval', 'backdate_days', 'duplicate_days', 'negative_cash', 'payroll_mode', 'dues_mode']]] as [$mark, $heading, $names])
        <h3>{{ $heading }}</h3>
        <div class="row" {!! $mark !!}>
        @foreach ($names as $name)
            @include('hisab::field', ['name' => $name, 'label' => __($fields[$name][0]), 'type' => $fields[$name][1], 'options' => $fields[$name][3], 'value' => $values[$name], 'required' => $fields[$name][1] === 'select'])
        @endforeach
        </div>
    @endforeach
    <h3>{{ __('Logo') }}</h3>
    <div class="row" data-manual="settings-logo">
        @if ($values['logo'])<img src="{{ $values['logo'] }}" alt="{{ __('Logo') }}" style="max-height: 70px"><label><input type="checkbox" name="remove_logo" value="1"> {{ __('Remove') }}</label>@endif
        <div class="col-auto"><label class="form-label" for="logo">{{ __('PNG or JPG, up to 200 KB') }}</label><input class="form-control" type="file" id="logo" name="logo" accept=".png,.jpg,.jpeg"></div>
    </div>
    <button class="btn btn-primary" data-manual="settings-save">{{ __('Save') }}</button>
</form>
