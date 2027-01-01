<form method="post" action="{{ route('hisab.layouts.store') }}" class="row" data-manual="layouts-new">@csrf
    @include('hisab::field', ['name' => 'name', 'label' => __('Name'), 'type' => 'text', 'required' => true])
    @include('hisab::field', ['name' => 'from', 'label' => __('Start with'), 'type' => 'select', 'required' => true, 'value' => 'statement',
        'options' => collect(['statement' => __('A usual monthly statement'), 'empty' => __('An empty page')])->union($layouts->map(fn ($n) => __('A copy of :name', ['name' => $n])))])
    <div class="col-auto"><button class="btn btn-primary">{{ __('Make a report') }}</button></div>
</form>
<table class="table" data-manual="layouts-list">
    <tbody>
    @forelse ($layouts as $id => $name)
        <tr><td>{{ $name }}</td><td><a href="{{ route('hisab.layouts.edit', $id) }}">{{ __('Change') }}</a></td><td><a href="{{ route('hisab.reports.own.show', $id) }}">{{ __('Show') }}</a></td></tr>
    @empty
        <tr><td>{{ __('Nothing here yet.') }}</td></tr>
    @endforelse
    </tbody>
</table>
