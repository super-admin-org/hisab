<details class="card manual" open>
    <summary>{{ $manual['heading'] }}</summary>
    <p>{{ $manual['intro'] }}</p>
    <ol>
        @foreach ($manual['steps'] as $step)
            <li>{{ $step }}</li>
        @endforeach
    </ol>
    <a href="{{ $manual['url'] }}" target="_blank" rel="noopener">{{ $manual['more'] }}</a>
</details>
