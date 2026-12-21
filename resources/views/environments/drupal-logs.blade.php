@php
    $source ??= 'drupal';
    $lines ??= 100;
@endphp
@if (request()->boolean('modal'))
    <div class="space-y-4">
        @include('environments.partials.log-sources', ['modal' => true])
        @include('environments.partials.logs-body')
    </div>
@else
    <x-app-layout :title="$env->name . ' — Logs'" :currentSite="$site">
        <div class="max-w-5xl mx-auto space-y-6">
            <div class="flex items-center gap-3 text-sm text-fg-muted">
                <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-fg">{{ $site->name }}</a>
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-fg">{{ $env->name }}</a>
                <span>›</span>
                <span>Logs</span>
            </div>

            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-bold text-fg">Logs</h1>
                <div class="flex items-center gap-2">
                    <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $source, 'lines' => in_array($source, ['access', 'error'], true) ? $lines : null]) }}"
                        class="px-3 py-1.5 text-sm border border-line-control rounded-lg hover:bg-subtle font-medium">Refresh</a>
                    @if ($source === 'drupal')
                        <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                            @csrf
                            <button type="submit"
                                class="px-3 py-1.5 text-sm bg-accent-solid text-accent-on rounded-lg hover:bg-accent-solid-hover font-medium">Clear
                                cache</button>
                        </form>
                    @endif
                </div>
            </div>

            @include('environments.partials.tabs', ['current' => 'logs'])

            @include('environments.partials.log-sources', ['modal' => false])

            <div class="bg-surface rounded-xl border border-line p-5">
                @include('environments.partials.logs-body')
            </div>
        </div>
    </x-app-layout>
@endif
