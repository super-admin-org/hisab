<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { max-width: 1000px; margin: 24px auto; padding: 0 16px; font: 14px/1.45 system-ui, sans-serif; color: #000; background: #fff; }
        header { display: flex; gap: 16px; align-items: center; border-bottom: 2px solid #000; padding-bottom: 10px; }
        header img { max-height: 70px; max-width: 160px; }
        h1, h2 { margin: 0; font-size: 20px; }
        h2 { margin: 14px 0 4px; font-size: 17px; }
        table { width: 100%; border-collapse: collapse; margin: 10px 0; }
        th, td { padding: 4px 6px; border: 1px solid #999; text-align: left; vertical-align: top; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        .text-end { text-align: right; font-variant-numeric: tabular-nums; }
        .bold td { font-weight: 700; }
        .signatures { display: flex; gap: 32px; justify-content: space-between; margin-top: 70px; }
        .signatures div { flex: 1; border-top: 1px solid #000; padding-top: 4px; text-align: center; }
        .cancelled { padding: 8px; border: 3px solid #b00020; color: #b00020; font-size: 20px; font-weight: 700; text-align: center; }
        .about { margin: 0; }
        @page { margin: 14mm; }
        @media print { .no-print { display: none; } body { margin: 0; max-width: none; padding: 0; } }
    </style>
</head>
<body>
    <p class="no-print"><button type="button" onclick="window.print()">{{ __('Print') }}</button></p>
    <header>
        @if ($logo)<img src="{{ $logo }}" alt="">@endif
        <div><h1>{{ $company->legal_name }}</h1>{{ implode(' · ', array_filter([$address, $phone])) }}</div>
    </header>
    <h2>{{ $title }}</h2>
    {!! $body !!}
    @if ($signatures)
        <div class="signatures">@foreach ($signatures as $s)<div>{{ $s }}</div>@endforeach</div>
    @endif
</body>
</html>
