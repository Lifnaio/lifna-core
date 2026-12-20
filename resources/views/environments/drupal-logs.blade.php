@if (request()->boolean('modal'))
    @include('environments.partials.drupal-logs-content', compact('site', 'env', 'result', 'entries', 'groups', 'installPending'))
@else
    <x-app-layout :title="$env->name . ' — Drupal logs'" :currentSite="$site">
        <div class="max-w-5xl mx-auto space-y-6">
            <div class="flex items-center gap-3 text-sm text-fg-muted">
                <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-fg">{{ $site->name }}</a>
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-fg">{{ $env->name }}</a>
                <span>›</span>
                <span>Drupal logs</span>
            </div>

            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-bold text-fg">Drupal logs (watchdog)</h1>
                <div class="flex items-center gap-2">
                    <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                        class="px-3 py-1.5 text-sm border border-line-control rounded-lg hover:bg-subtle font-medium">Refresh</a>
                    <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                        @csrf
                        <button type="submit"
                            class="px-3 py-1.5 text-sm bg-accent-solid text-accent-on rounded-lg hover:bg-accent-solid-hover font-medium">Clear
                            cache</button>
                    </form>
                </div>
            </div>

            @include('environments.partials.tabs', ['current' => 'logs'])

            <div class="bg-surface rounded-xl border border-line p-5">
                @include('environments.partials.drupal-logs-content', compact('site', 'env', 'result', 'entries', 'groups', 'installPending'))
            </div>
        </div>
    </x-app-layout>
@endif
