{{-- A report the company designed: $d from Layouts::document(). --}}
@foreach ($d['blocks'] as $b)
    @if ($b['type'] === 'text')
        <p class="{{ $b['style'] === 'CENTRE' ? 'centre' : '' }}" style="{{ ['HEADING' => 'font-size: 17px; font-weight: bold', 'BOLD' => 'font-weight: bold', 'CENTRE' => 'text-align: center; font-weight: bold'][$b['style']] ?? '' }}">{!! nl2br(e($b['text'])) !!}</p>
    @elseif ($b['type'] === 'table')
        @if ($b['title'] !== '')<h3>{{ $b['title'] }}</h3>@endif
        @include('hisab::table', ['table' => $b['table'], 'about' => null, 'links' => $links ?? null])
    @elseif ($b['type'] === 'signatures')
        @include('hisab::signatures', ['names' => $b['names']])
    @else
        <div class="new-page"></div>
    @endif
@endforeach
