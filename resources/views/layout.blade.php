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
        nav details { position: relative; }
        nav summary { cursor: pointer; font-weight: 600; }
        nav details > div { position: absolute; z-index: 10; display: grid; gap: 2px; min-width: 240px; max-height: 75vh; overflow-y: auto; padding: 8px 12px; background: #fff; border: 1px solid #d9dde3; border-radius: 6px; }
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
        .bold td { font-weight: 700; }
        .text-muted { color: #5b6672; }
        .manual { margin-top: 24px; }
        .manual summary { font-weight: 600; cursor: pointer; }
        .manual li { margin-bottom: 4px; }
    </style>
</head>
<body>
    <nav>
        @foreach (\SuperAdmin\Admin\Hisab\Screens::menu() as $group => $menu)
            <details><summary>{{ __($group) }}</summary><div>
                @foreach ($menu['items'] as $path => [$label])<a href="{{ url(trim(config('hisab.web.prefix').'/'.$path, '/')) }}">{{ __($label) }}</a>@endforeach
            </div></details>
        @endforeach
    </nav>
    <script>
        // One menu open at a time, closed by a click elsewhere.
        document.addEventListener('click', function (e) {
            document.querySelectorAll('nav details[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
        });
    </script>
    <main>
        <h1>{{ $title }}</h1>
        @include('hisab::frame')
        @if ($manual)
            @include('hisab::manual')
        @endif
    </main>
</body>
</html>
