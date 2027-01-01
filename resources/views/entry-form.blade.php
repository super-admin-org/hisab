@php($v = fn (string $name, $default = null) => $entry->{$name} ?? $default)
@if ($id === null)
    <form method="get" class="row" action="{{ route('hisab.entries.create') }}" data-manual="entry-kind">
        <div class="col-auto"><label class="form-label" for="kind">{{ __('Kind') }}</label>
            <select class="form-select" id="kind" name="kind" onchange="var h = this.form.elements.head; if (h) h.value = ''; this.form.submit()">
                @foreach ($kinds as $k => $label)<option value="{{ $k }}" {{ $kind === $k ? 'selected' : '' }}>{{ $label }}</option>@endforeach
            </select></div>
        @if (in_array($kind, ['INCOME', 'EXPENSE'], true))
            <div class="col-auto"><label class="form-label" for="head">{{ __('What is it for?') }}</label>
                <select class="form-select" id="head" name="head" onchange="this.form.submit()">
                    <option value=""></option>
                    @foreach ($heads as $k => $label)<option value="{{ $k }}" {{ (string) ($head->id ?? '') === (string) $k ? 'selected' : '' }}>{{ $label }}</option>@endforeach
                </select></div>
        @endif
        @if ($replaces)<input type="hidden" name="replaces" value="{{ $replaces }}">@endif
        <div class="col-auto"><button class="btn btn-light">{{ __('Choose') }}</button></div>
    </form>
    @if ($heads->isEmpty() && ! $ready)
        <p>{{ __('There are no heads yet.') }} <a href="{{ route('hisab.setup.heads') }}">{{ __('Income and expense heads') }}</a></p>
    @endif
@endif
@if ($ready)
<form method="post" action="{{ $id === null ? route('hisab.entries.store') : route('hisab.entries.update', $id) }}" enctype="multipart/form-data">
    @csrf
    @if ($id !== null) @method('put') @endif
    <input type="hidden" name="submission_id" value="{{ $submission }}">
    <input type="hidden" name="kind" value="{{ $kind }}">
    @if ($head)<input type="hidden" name="template_id" value="{{ $head->id }}">@endif
    @if ($replaces)<input type="hidden" name="replaces_id" value="{{ $replaces }}">@endif
    @if ($id !== null)<h3>{{ $head->name ?? $kinds[$kind] }}</h3>@endif
    @if ($id !== null && $entry->return_comment)<p class="alert alert-danger">{{ __('Sent back') }}: {{ $entry->return_comment }}</p>@endif

    @if ($warnings)
        <div class="alert alert-danger" role="alert" data-manual="entry-warnings">
            <strong>{{ __('Please check this first. Nothing is saved yet.') }}</strong>
            @foreach ($warnings as $text)<div>{{ $text }}</div>@endforeach
            <label><input type="checkbox" name="accepted" value="1"> {{ __('I have checked it. It is right.') }}</label>
            <div>{{ __('If you attached files, choose them again.') }}</div>
        </div>
    @endif

    <div class="row" data-manual="entry-main">
        @include('hisab::field', ['name' => 'date', 'label' => __('Date'), 'type' => 'date', 'required' => true, 'value' => $v('entry_date', now()->toDateString())])
        @include('hisab::field', ['name' => 'amount', 'label' => __('Amount'), 'type' => 'money', 'required' => true, 'value' => $v('amount', request()->query('amount'))])
        @if ($kind !== 'FUND_TRANSFER')
            @include('hisab::field', ['name' => 'money_account_id', 'label' => ['INCOME' => __('Received in'), 'EXPENSE' => __('Paid from'), 'TRANSFER' => __('From account')][$kind], 'type' => 'select', 'required' => true,
                'options' => $money, 'value' => $v('money_account_id', $head->money_account_id ?? $money->keys()->first())])
        @endif
        @if ($kind === 'TRANSFER')
            @include('hisab::field', ['name' => 'to_money_account_id', 'label' => __('Into account'), 'type' => 'select', 'required' => true, 'options' => $money, 'value' => $v('to_money_account_id')])
        @endif
        @if ($funds->isNotEmpty() && $kind !== 'TRANSFER')
            @include('hisab::field', ['name' => 'fund_id', 'label' => $kind === 'FUND_TRANSFER' ? __('From fund') : __('Fund'), 'type' => 'select', 'required' => $kind === 'FUND_TRANSFER', 'options' => $funds, 'value' => $v('fund_id', $fund)])
        @endif
        @if ($kind === 'FUND_TRANSFER')
            @include('hisab::field', ['name' => 'to_fund_id', 'label' => __('Into fund'), 'type' => 'select', 'required' => true, 'options' => $funds, 'value' => $v('to_fund_id')])
        @endif
    </div>
    <div class="row" data-manual="entry-more">
        @if ($head && $head->party_rule !== 'NONE')
            @include('hisab::field', ['name' => 'party_id', 'label' => $kind === 'INCOME' ? __('Received from') : __('Paid to'), 'type' => 'select', 'required' => $head->party_rule === 'REQUIRED', 'options' => $parties, 'value' => $v('party_id', $party)])
        @endif
        @if ($head && $head->cost_centre_rule !== 'NONE')
            @include('hisab::field', ['name' => 'cost_centre_id', 'label' => __('Cost centre'), 'type' => 'select', 'required' => $head->cost_centre_rule === 'REQUIRED', 'options' => $centres, 'value' => $v('cost_centre_id')])
        @endif
        @if ($head && $head->bill_month_rule !== 'NONE')
            @include('hisab::field', ['name' => 'bill_month', 'label' => __('Month of the bill, like 2026-08'), 'type' => 'month', 'required' => $head->bill_month_rule === 'REQUIRED', 'value' => $v('bill_month', $month)])
        @endif
        @include('hisab::field', ['name' => 'instrument_no', 'label' => __('Cheque number'), 'type' => 'text', 'value' => $v('instrument_no')])
        @include('hisab::field', ['name' => 'reference', 'label' => __('Reference'), 'type' => 'text', 'value' => $v('reference')])
        @include('hisab::field', ['name' => 'narration', 'label' => __('Narration'), 'type' => 'text', 'wide' => true, 'required' => $head && $head->needs_narration, 'value' => $v('narration')])
    </div>
    @if ($custom->isNotEmpty())
        <div class="row">
        @foreach ($custom as $c)
            @include('hisab::field', ['name' => 'custom['.$c->code.']', 'label' => $c->label, 'type' => ['NUMBER' => 'text', 'DATE' => 'date', 'SELECT' => 'select', 'CHECKBOX' => 'check'][$c->type] ?? 'text',
                'required' => (bool) $c->is_required, 'options' => array_combine($o = \SuperAdmin\Admin\Hisab\CustomFields::choices($c), $o), 'value' => $customValues[$c->code] ?? null])
        @endforeach
        </div>
    @endif
    <div class="row" data-manual="entry-files"><div class="col-auto"><label class="form-label" for="files">{{ __('Bill or paper (PDF or picture, up to :mb MB each)', ['mb' => round(config('hisab.files.max_kb') / 1024, 1)]) }}{{ $head && $head->needs_file ? ' *' : '' }}</label>
        <input class="form-control" type="file" id="files" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp"></div></div>
    <button class="btn btn-primary" data-manual="entry-save">{{ __('Save entry') }}</button>
</form>
@endif
