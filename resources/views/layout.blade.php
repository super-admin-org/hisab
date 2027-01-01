<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 system-ui, sans-serif; color: #1f2933; background: #f4f5f7; }
        nav { display: flex; flex-wrap: wrap; gap: 4px 20px; padding: 12px 24px; background: #fff; border-bottom: 1px solid #d9dde3; }
        main { max-width: 1200px; margin: 0 auto; padding: 24px 16px; }
        h1 { margin: 0 0 16px; font-size: 24px; }
        a { color: #14539a; }
        .card { background: #fff; border: 1px solid #d9dde3; border-radius: 6px; padding: 16px; }
        .alert { padding: 10px 14px; margin-bottom: 16px; border: 1px solid; border-radius: 6px; }
        .alert-success { background: #eaf6ec; border-color: #a9d5b1; }
        .alert-danger { background: #fdeceb; border-color: #eeb4af; }
        .table-responsive { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .table th, .table td { padding: 6px 8px; border-bottom: 1px solid #e6e9ed; text-align: left; vertical-align: top; }
        .table .text-end { text-align: right; font-variant-numeric: tabular-nums; }
        .form-label { display: block; font-size: 13px; }
        .form-control, .form-select { width: 100%; padding: 6px 8px; font: inherit; border: 1px solid #aab2bd; border-radius: 4px; background: #fff; }
        .btn { padding: 6px 14px; font: inherit; color: #14539a; background: #fff; border: 1px solid #14539a; border-radius: 4px; cursor: pointer; text-decoration: none; }
        .btn-primary { color: #fff; background: #14539a; }
        .text-muted { color: #5b6672; }
        .manual { margin-top: 24px; }
        .manual summary { font-weight: 600; cursor: pointer; }
        .manual li { margin-bottom: 4px; }
    </style>
</head>
<body>
    <nav>
        <a href="{{ route('hisab.vouchers') }}">{{ __('Vouchers') }}</a>
        <a href="{{ route('hisab.accounts') }}">{{ __('Chart of accounts') }}</a>
        @foreach (\SuperAdmin\Admin\Hisab\Http\ReportController::REPORTS as $key => $label)
            <a href="{{ route('hisab.reports', $key) }}">{{ __($label) }}</a>
        @endforeach
        <a href="{{ route('hisab.years') }}">{{ __('Fiscal years') }}</a>
    </nav>
    <main>
        <h1>{{ $title }}</h1>
        @include('hisab::frame')
        @if ($manual)
            @include('hisab::manual')
        @endif
    </main>
</body>
</html>
