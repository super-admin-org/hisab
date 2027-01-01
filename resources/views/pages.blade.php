@if ($rows->hasPages())
    <p>
        @if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">{{ __('Newer') }}</a>@endif
        {{ __('Page :page of :last', ['page' => $rows->currentPage(), 'last' => $rows->lastPage()]) }}
        @if ($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">{{ __('Older') }}</a>@endif
    </p>
@endif
