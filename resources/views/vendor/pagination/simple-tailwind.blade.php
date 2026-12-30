{{-- Previous and next only, in the app's own style (.page-link in resources/css/app.css) --}}
@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}" class="flex items-center justify-between gap-2">
        @if ($paginator->onFirstPage())
            <span class="page-link page-link-off">{!! __('pagination.previous') !!}</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="page-link">{!! __('pagination.previous') !!}</a>
        @endif

        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="page-link">{!! __('pagination.next') !!}</a>
        @else
            <span class="page-link page-link-off">{!! __('pagination.next') !!}</span>
        @endif
    </nav>
@endif
