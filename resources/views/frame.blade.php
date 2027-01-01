@if (session('hisab'))
    <div class="alert alert-success" role="status">{{ session('hisab') }}</div>
@endif
@if ($errors->any())
    <div class="alert alert-danger" role="alert">
        @foreach ($errors->all() as $message)
            <div>{{ $message }}</div>
        @endforeach
    </div>
@endif
{{-- The templates of the panel do not all know these layout classes. --}}
<style>
    .hisab form.row, .hisab div.row { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin: 0 0 16px; }
    .hisab .row > * { flex: 0 0 auto; width: auto; max-width: 100%; margin: 0; }
    .hisab .row > :not(.btn):not(.alert) { padding: 0; }
    .hisab .row > .col { flex: 1 1 260px; }
    .hisab .row select { max-width: 320px; }
    .hisab .form-label { display: block; }
    .hisab select { appearance: auto; }
    .hisab h3 { margin: 16px 0 8px; }
    .hisab .table th.text-end, .hisab .table td.text-end { text-align: right; font-variant-numeric: tabular-nums; }
    .hisab .bold td { font-weight: 700; }
    .hisab .text-nowrap { white-space: nowrap; }
    .hisab a:not(.btn) { text-decoration: underline; }
</style>
<div class="card hisab"><div class="card-body">
    {!! $body !!}
</div></div>
