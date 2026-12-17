{{-- Every environment settings page opens with this, so the tabs and the menu stay put while the content changes. --}}
@php
    $settingsPages = [
        'general' => ['label' => 'General', 'url' => route('environments.settings', [$site->slug, $env->slug])],
        'deployments' => ['label' => 'Deployments', 'url' => route('environments.commands', [$site->slug, $env->slug])],
        'workers' => ['label' => 'Workers', 'url' => route('environments.workers', [$site->slug, $env->slug])],
    ];
    // The variables page is for editors only, so the menu leaves it out for everyone else.
    if (auth()->user()?->can('update', $site)) {
        $settingsPages['variables'] = ['label' => 'Variables', 'url' => route('environments.env-vars', [$site->slug, $env->slug])];
    }
@endphp

@include('environments.partials.feature-modal')

<div class="mb-6">
    @include('environments.partials.tabs', ['current' => 'settings'])
</div>

<div class="grid grid-cols-1 gap-6 lg:grid-cols-[180px,minmax(0,1fr)]" data-environment-settings-shell>
    <nav aria-label="Settings" data-settings-nav class="min-w-0">
        <ul class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1 lg:sticky lg:top-4 lg:mx-0 lg:block lg:space-y-0.5 lg:overflow-visible lg:p-0">
            @foreach ($settingsPages as $key => $page)
                <li class="shrink-0">
                    <a href="{{ $page['url'] }}" @if ($current === $key) aria-current="page" @endif data-settings-page="{{ $key }}"
                        class="block whitespace-nowrap rounded-lg px-3 py-1.5 text-sm {{ $current === $key ? 'bg-white font-semibold text-slate-950 shadow-sm ring-1 ring-slate-200' : 'text-slate-600 hover:bg-white hover:text-slate-900' }}">{{ $page['label'] }}</a>
                </li>
            @endforeach
        </ul>
    </nav>

    <div class="min-w-0">
