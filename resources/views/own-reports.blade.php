<table class="table" data-manual="own-list">
    <tbody>
    @forelse ($layouts as $id => $name)
        <tr><td><a href="{{ route('hisab.reports.own.show', $id) }}">{{ $name }}</a></td></tr>
    @empty
        <tr><td>{{ __('Nobody has designed a report yet.') }} <a href="{{ route('hisab.layouts') }}">{{ __('Report designer') }}</a></td></tr>
    @endforelse
    </tbody>
</table>
