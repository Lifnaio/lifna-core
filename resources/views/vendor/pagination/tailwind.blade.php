@php
    $step = 'inline-flex min-h-9 items-center justify-center gap-1.5 rounded-control border px-3 text-sm font-medium';
    $live =
        'border-line bg-surface text-fg hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
    $off = 'border-transparent text-fg-muted';
@endphp
@if ($paginator->hasPages())
    <nav aria-label="Pages" class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-fg-muted">
            {{ $paginator->firstItem() ? 'Showing ' . $paginator->firstItem() . ' to ' . $paginator->lastItem() . ' of ' . $paginator->total() : 'Nothing on this page' }}
        </p>
        <div class="flex flex-wrap items-center gap-1">
            @if ($paginator->onFirstPage())
                <span class="{{ $step }} {{ $off }}">Previous</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $step }} {{ $live }}">Previous</a>
            @endif
            @foreach ($elements as $element)
                @if (is_string($element))
                    <span class="px-2 text-sm text-fg-muted max-sm:hidden" aria-hidden="true">…</span>
                @else
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span aria-current="page" class="{{ $step }} border-line-strong bg-subtle text-fg max-sm:hidden"><span class="sr-only">Page
                                </span>{{ $page }}</span>
                        @else
                            <a href="{{ $url }}" class="{{ $step }} {{ $live }} max-sm:hidden"><span class="sr-only">Page
                                </span>{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $step }} {{ $live }}">Next</a>
            @else
                <span class="{{ $step }} {{ $off }}">Next</span>
            @endif
        </div>
    </nav>
@endif
