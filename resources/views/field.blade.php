{{-- One field of a form: $name, $label, $type, $options, $value, $required. --}}
@php($key = str_replace(['[', ']'], ['.', ''], $name))
@php($id = 'f-'.str_replace('.', '-', $key))
@php($required = $required ?? false)
@if ($type === 'check')
    @php($checked = session()->hasOldInput() ? (bool) old($key) : (bool) ($value ?? false))
    <div class="col-auto"><label><input type="checkbox" name="{{ $name }}" value="1" {{ $checked ? 'checked' : '' }}> {{ $label }}</label></div>
@else
    @php($value = old($key, $value ?? null))
    <div class="{{ ($wide ?? false) || $type === 'area' ? 'col' : 'col-auto' }}"><label class="form-label" for="{{ $id }}">{{ $label }}{{ $required ? ' *' : '' }}</label>
    @if ($type === 'select')
        <select class="form-select" id="{{ $id }}" name="{{ $name }}" {{ $required ? 'required' : '' }}>
            @if (! $required || $value === null)<option value=""></option>@endif
            @foreach ($options as $k => $text)
                <option value="{{ $k }}" {{ (string) $value === (string) $k ? 'selected' : '' }}>{{ $text }}</option>
            @endforeach
        </select>
    @elseif ($type === 'multi')
        <select class="form-select" id="{{ $id }}" name="{{ $name }}[]" multiple size="8" {{ $required ? 'required' : '' }}>
            @foreach ($options as $k => $text)
                <option value="{{ $k }}" {{ in_array((string) $k, array_map('strval', (array) $value), true) ? 'selected' : '' }}>{{ $text }}</option>
            @endforeach
        </select>
    @elseif ($type === 'area')
        <textarea class="form-control" id="{{ $id }}" name="{{ $name }}" rows="2" {{ $required ? 'required' : '' }}>{{ $value }}</textarea>
    @else
        <input class="form-control" id="{{ $id }}" name="{{ $name }}" value="{{ $type === 'money' && is_numeric($value) ? \OpenHisab\Support\Money::out($value) : $value }}"
            type="{{ ['date' => 'date', 'month' => 'month', 'number' => 'number'][$type] ?? 'text' }}" {{ $type === 'money' ? 'inputmode=decimal' : '' }} {{ $required ? 'required' : '' }}>
    @endif
    </div>
@endif
