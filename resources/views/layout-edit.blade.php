@php($L = \SuperAdmin\Admin\Hisab\Layouts::class)
@php($t = fn (array $names) => array_map(fn ($n) => __($n), $names))
<form method="post" action="{{ route('hisab.layouts.update', $layout->id) }}" class="row" data-manual="layout-paper">@csrf @method('put')
    @include('hisab::field', ['name' => 'name', 'label' => __('Name'), 'type' => 'text', 'required' => true, 'value' => $layout->name])
    @include('hisab::field', ['name' => 'sort', 'label' => __('Order'), 'type' => 'number', 'value' => $layout->sort])
    @include('hisab::field', ['name' => 'letterhead', 'label' => __('Name and address on top'), 'type' => 'check', 'value' => $layout->letterhead])
    @include('hisab::field', ['name' => 'heading', 'label' => __('Name of the report as heading'), 'type' => 'check', 'value' => $layout->heading])
    @include('hisab::field', ['name' => 'landscape', 'label' => __('Wide paper'), 'type' => 'check', 'value' => $layout->landscape])
    <div class="col-auto"><button class="btn btn-primary">{{ __('Save') }}</button>
        <a class="btn btn-light" data-manual="layout-show" href="{{ route('hisab.reports.own.show', $layout->id) }}" target="_blank" rel="noopener">{{ __('Show the report') }}</a></div>
</form>
{{-- Each part is a form of its own. What was typed comes back only into the part it was typed in. --}}
@foreach ($layout->blocks as $n => $b)
    @php($mine = old('block') === $b['id'])
    @php($v = $mine ? session()->getOldInput() : $b)
    <form method="post" action="{{ route('hisab.layouts.block', [$layout->id, $b['id']]) }}" id="part-{{ $b['id'] }}" style="border: 1px solid #c9d0d9; border-radius: 6px; padding: 12px; margin: 0 0 12px" {!! $n === 0 ? 'data-manual="layout-part"' : '' !!}>@csrf
        <input type="hidden" name="block" value="{{ $b['id'] }}">
        <div class="row" style="justify-content: space-between">
            <strong>{{ $n + 1 }}. {{ __($L::BLOCKS[$b['type']]) }}</strong>
            <span {!! $n === 0 ? 'data-manual="layout-move"' : '' !!}>
                {{-- First, so that the Enter key saves and does not move or delete. --}}
                @if ($b['type'] !== 'break')<button class="btn btn-primary" name="action" value="save">{{ __('Save this part') }}</button>@endif
                <button class="btn btn-light" name="action" value="up" formnovalidate {{ $n === 0 ? 'disabled' : '' }}>{{ __('Up') }}</button>
                <button class="btn btn-light" name="action" value="down" formnovalidate {{ $n === count($layout->blocks) - 1 ? 'disabled' : '' }}>{{ __('Down') }}</button>
                <button class="btn btn-light" name="action" value="delete" formnovalidate>{{ __('Take out') }}</button>
            </span>
        </div>
        @php($title = ($b['type'] === 'text' || $b['type'] === 'signatures' || $b['type'] === 'break') ? null : ($v['title'] ?? ''))
        @if ($title !== null)
            <label class="form-label">{{ __('Title') }}<input class="form-control" name="title" maxlength="200" value="{{ $title }}"></label>
        @endif
        @if ($b['type'] === 'text')
            <label class="form-label">{{ __('Text') }}<textarea class="form-control" name="text" rows="3" maxlength="2000">{{ $v['text'] ?? '' }}</textarea></label>
            <label class="form-label">{{ __('Look') }}<select class="form-select" name="style" style="width: auto">@foreach ($t($L::STYLES) as $k => $name)<option value="{{ $k }}" {{ ($v['style'] ?? '') === $k ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></label>
            <small>{{ __('These are filled in by themselves:') }} {{ implode(' ', array_map(fn ($w) => '{'.$w.'}', $L::WORDS)) }}</small>
        @elseif ($b['type'] === 'signatures')
            <label class="form-label">{{ __('Names under the lines, with commas') }}<input class="form-control" name="names" maxlength="300" value="{{ $v['names'] ?? '' }}"></label>
        @elseif ($b['type'] === 'sides')
            <label><input type="checkbox" name="words" value="1" {{ ! empty($v['words']) ? 'checked' : '' }}> {{ __('Totals in words') }}</label>
        @elseif ($b['type'] === 'report')
            <div class="row">
                <label class="form-label">{{ __('Report') }}<select class="form-select" name="report">@foreach ($reports as $k => $name)<option value="{{ $k }}" {{ ($v['report'] ?? '') === $k ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></label>
                <label class="form-label">{{ __('Ledger') }} ({{ __('only for the report Ledger') }})<select class="form-select" name="account"><option value=""></option>@foreach ($ledgers as $k => $name)<option value="{{ $k }}" {{ (string) ($v['account'] ?? '') === (string) $k ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></label>
                <label class="form-label">{{ __('Party') }} ({{ __('only for the report Party statement') }})<select class="form-select" name="party"><option value=""></option>@foreach ($parties as $k => $name)<option value="{{ $k }}" {{ (string) ($v['party'] ?? '') === (string) $k ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></label>
                <label><input type="checkbox" name="codes" value="1" {{ ! empty($v['codes']) ? 'checked' : '' }}> {{ __('Show codes') }}</label>
                <label><input type="checkbox" name="zero" value="1" {{ ! empty($v['zero']) ? 'checked' : '' }}> {{ __('Show lines with zero') }}</label>
            </div>
        @elseif ($b['type'] === 'figures')
            <div class="row">{{ __('Columns') }}: @foreach ($t($L::PERIODS) as $k => $name)<label><input type="checkbox" name="periods[]" value="{{ $k }}" {{ in_array($k, (array) ($v['periods'] ?? []), true) ? 'checked' : '' }}> {{ $name }}</label>@endforeach</div>
            <div class="table-responsive"><table class="table">
                <thead><tr><th></th><th>{{ __('Name of the line') }}</th><th>{{ __('It shows') }}</th><th>{{ __('Codes of ledgers, or a formula') }}</th><th>{{ __('Bold') }}</th></tr></thead>
                <tbody>
                @php($lines = array_values((array) ($v['lines'] ?? [])))
                @for ($i = 0; $i < ($mine ? count($lines) : count($lines) + 5); $i++)
                    @php($line = $lines[$i] ?? [])
                    <tr><td>L{{ $i + 1 }}</td>
                        <td><input class="form-control" name="lines[{{ $i }}][label]" maxlength="200" value="{{ $line['label'] ?? '' }}" aria-label="{{ __('Name of the line') }} {{ $i + 1 }}"></td>
                        <td><select class="form-select" name="lines[{{ $i }}][what]" aria-label="{{ __('It shows') }} {{ $i + 1 }}">@foreach ($t($L::FIGURES) as $k => $name)<option value="{{ $k }}" {{ ($line['what'] ?? '') === $k ? 'selected' : '' }}>{{ $name }}</option>@endforeach</select></td>
                        <td><input class="form-control" name="lines[{{ $i }}][of]" maxlength="300" value="{{ $line['of'] ?? '' }}" aria-label="{{ __('Codes of ledgers, or a formula') }} {{ $i + 1 }}"></td>
                        <td><input type="checkbox" name="lines[{{ $i }}][bold]" value="1" {{ ! empty($line['bold']) ? 'checked' : '' }} aria-label="{{ __('Bold') }} {{ $i + 1 }}"></td></tr>
                @endfor
                </tbody>
            </table></div>
            <small>{{ __('41 means every ledger whose code begins with 41. Several codes have commas between them. A formula uses the lines above it, like L1 + L2 - L3. An empty name takes the line out. Save to get more empty lines.') }}</small>
        @endif
    </form>
@endforeach
<form method="post" action="{{ route('hisab.layouts.add', $layout->id) }}" class="row" data-manual="layout-add">@csrf
    <div class="col-auto"><label class="form-label" for="type">{{ __('New part') }}</label><select class="form-select" id="type" name="type">@foreach ($t($L::BLOCKS) as $k => $name)<option value="{{ $k }}">{{ $name }}</option>@endforeach</select></div>
    <div class="col-auto"><button class="btn btn-primary">{{ __('Add') }}</button></div>
</form>
<form method="post" action="{{ route('hisab.layouts.destroy', $layout->id) }}" onsubmit="return confirm(this.dataset.ask)" data-ask="{{ __('Delete this report?') }}">@csrf @method('delete')<button class="btn btn-light">{{ __('Delete this report') }}</button></form>
