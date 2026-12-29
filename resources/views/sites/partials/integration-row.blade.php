{{--
    One service a site can be connected to. Every one looks the same: what it is, whether it is connected, and one
    button. Its form stays folded until someone asks for it, or comes back with a mistake in it.
    Give it a view (the partial with the form) or an href (where it is managed instead).
--}}
@php
    $view ??= null;
    $href ??= null;
@endphp
<li id="{{ $id }}" class="scroll-mt-6" data-integration-row="{{ $id }}" data-integration-status="{{ $status[1] }}">
    @if ($view)
        <details class="group/integration" @if ($open ?? false) open @endif>
            <summary
                class="flex cursor-pointer list-none flex-wrap items-center gap-x-4 gap-y-3 p-4 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent sm:px-5 [&::-webkit-details-marker]:hidden">
                @include('sites.partials.integration-head')
                <span
                    class="inline-flex h-8 items-center rounded-control border border-line-strong bg-surface px-3 font-medium text-fg shadow-surface max-sm:ml-12">
                    <span class="group-open/integration:hidden">{{ $action }}<span class="sr-only"> {{ $name }}</span></span>
                    <span class="hidden group-open/integration:inline">Close<span class="sr-only"> {{ $name }}</span></span>
                </span>
            </summary>
            <div class="border-t border-line p-4 sm:px-5">@include($view)</div>
        </details>
    @else
        <div class="flex flex-wrap items-center gap-x-4 gap-y-3 p-4 sm:px-5">
            @include('sites.partials.integration-head')
            @if ($href)
                <x-lifna::button variant="secondary" class="max-sm:ml-12" :href="$href" :aria-label="$action . ' ' . $name">{{ $action }}</x-lifna::button>
            @endif
        </div>
    @endif
</li>
