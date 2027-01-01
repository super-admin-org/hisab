<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { max-width: 1000px; margin: 24px auto; padding: 0 16px; font: 14px/1.45 system-ui, sans-serif; color: #000; background: #fff; }
        table.plain, table.plain td { border: 0; }
        table.head { margin: 0; border-bottom: 2px solid #000; }
        table.head td { padding: 0 16px 10px 0; vertical-align: middle; }
        table.head td.logo { width: 1%; }
        table.head img { height: 70px; }
        h1, h2 { margin: 0; font-size: 20px; }
        h2 { margin: 14px 0 4px; font-size: 17px; }
        table { width: 100%; border-collapse: collapse; margin: 10px 0; }
        th, td { padding: 4px 6px; border: 1px solid #999; text-align: left; vertical-align: top; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        .text-end { text-align: right; font-variant-numeric: tabular-nums; }
        tr.bold td, td.bold { font-weight: bold; }
        table.signatures { margin-top: 70px; page-break-inside: avoid; }
        table.signatures td { text-align: center; }
        table.signatures td.line { border-top: 1px solid #000; }
        .centre { text-align: center; }
        .new-page { page-break-after: always; }
        .cancelled { padding: 8px; border: 3px solid #b00020; color: #b00020; font-size: 20px; font-weight: bold; text-align: center; }
        .about { margin: 0; }
        @page { margin: 14mm;{{ $landscape ? ' size: landscape;' : '' }} }
        @media print { .no-print { display: none; } body { margin: 0; max-width: none; padding: 0; } }
    </style>
</head>
<body>
    <p class="no-print"><button type="button" onclick="window.print()">{{ __('Print') }}</button>@if ($pdf) <a href="{{ $pdf }}" download>PDF</a>@endif</p>
    @if ($letterhead)
        <table class="plain head"><tr>@if ($logo)<td class="logo"><img src="{{ $logo }}" alt=""></td>@endif
            <td><h1>{{ $company->legal_name }}</h1>{{ implode(' · ', array_filter([$address, $phone])) }}</td></tr></table>
    @endif
    @if ($heading)<h2>{{ $title }}</h2>@endif
    {!! $body !!}
    @if ($signatures)
        @include('hisab::signatures', ['names' => $signatures])
    @endif
</body>
</html>
