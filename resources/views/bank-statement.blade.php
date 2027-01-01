@php($m = fn ($v) => \SuperAdmin\Admin\Hisab\Format::money($v))
<p>{{ $account->code }} {{ $account->name }} · {{ $r->statement_date }}</p>
<table class="table">
    <tbody>
        <tr><td>{{ __('Balance on the statement') }}</td><td class="text-end">{{ $m($s['bank']) }}</td></tr>
        <tr><td>{{ __('Received, not at the bank yet') }}</td><td class="text-end">+ {{ $m($s['deposits']) }}</td></tr>
        <tr><td>{{ __('Paid, not at the bank yet') }}</td><td class="text-end">− {{ $m($s['payments']) }}</td></tr>
        <tr class="bold"><td class="bold">{{ __('Together') }}</td><td class="text-end bold">{{ $m($s['adjusted']) }}</td></tr>
        <tr><td>{{ __('Balance in the books') }}</td><td class="text-end">{{ $m($s['book']) }}</td></tr>
        <tr class="bold"><td class="bold">{{ __('Difference') }}</td><td class="text-end bold">{{ $m($s['difference']) }}</td></tr>
    </tbody>
</table>
