<table class="plain signatures"><tr>
    @foreach (array_values($names) as $i => $name)@if ($i > 0)<td style="width: 24px"></td>@endif<td class="line">{{ $name }}</td>@endforeach
</tr></table>
