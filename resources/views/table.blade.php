@if (! empty($about))<p class="about">{{ $about }}</p>@endif
<table class="table">
    <thead><tr>@foreach ($table['columns'] as $c)<th class="{{ $c['num'] ? 'text-end' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach ($table['rows'] as $r)
        @php($url = $links === null ? null : (isset($r['voucher']) ? route('hisab.vouchers.show', $r['voucher']) : (isset($r['receipt']) ? route('hisab.receipts.show', $r['receipt'])
            : (isset($r['account']) ? route('hisab.reports', ['report' => 'ledger', 'account' => $r['account']] + $links) : null))))
        <tr class="{{ $r['bold'] ? 'bold' : '' }}">
        @foreach ($r['cells'] as $i => $cell)
            @php($num = $table['columns'][$i]['num'] ?? false)
            <td class="{{ $num ? 'text-end' : '' }}{{ $r['bold'] ? ' bold' : '' }}">@if ($url && $i === 1)<a href="{{ $url }}">{{ $cell }}</a>@else{{ $num && $cell !== '' ? \SuperAdmin\Admin\Hisab\Format::money($cell) : $cell }}@endif</td>
        @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
@if ($table['note'])<p class="text-muted">{{ $table['note'] }}</p>@endif
