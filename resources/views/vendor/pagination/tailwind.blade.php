{{-- Page links under a list, in the app's own style (.page-link in resources/css/app.css) --}}
@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}">

        <div class="flex items-center justify-between gap-2 sm:hidden">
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
        </div>

        <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between sm:gap-4">
            <p class="text-sm text-slate-600 dark:text-slate-300">
                {!! __('Showing') !!}
                @if ($paginator->firstItem())
                    <span class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ $paginator->firstItem() }}</span>
                    {!! __('to') !!}
                    <span class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ $paginator->lastItem() }}</span>
                @else
                    {{ $paginator->count() }}
                @endif
                {!! __('of') !!}
                <span class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ $paginator->total() }}</span>
                {!! __('results') !!}
            </p>

            <div class="flex items-center gap-1">
                @if ($paginator->onFirstPage())
                    <span class="page-link page-link-off px-2" aria-disabled="true" aria-label="{{ __('pagination.previous') }}"><x-icon name="chevron-left" class="h-4 w-4" /></span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="page-link px-2" aria-label="{{ __('pagination.previous') }}"><x-icon name="chevron-left" class="h-4 w-4" /></a>
                @endif

                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span class="px-1.5 text-sm text-slate-400" aria-disabled="true">{{ $element }}</span>
                    @endif

                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span class="page-link page-link-on" aria-current="page">{{ $page }}</span>
                            @else
                                <a href="{{ $url }}" class="page-link" aria-label="{{ __('Go to page :page', ['page' => $page]) }}">{{ $page }}</a>
                            @endif
                        @endforeach
                    @endif
                @endforeach

                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="page-link px-2" aria-label="{{ __('pagination.next') }}"><x-icon name="chevron-right" class="h-4 w-4" /></a>
                @else
                    <span class="page-link page-link-off px-2" aria-disabled="true" aria-label="{{ __('pagination.next') }}"><x-icon name="chevron-right" class="h-4 w-4" /></span>
                @endif
            </div>
        </div>
    </nav>
@endif
