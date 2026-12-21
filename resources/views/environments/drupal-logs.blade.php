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
            <div class="flex items-center gap-3 text-sm text-slate-500">
                <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-slate-900">{{ $site->name }}</a>
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-slate-900">{{ $env->name }}</a>
                <span>›</span>
                <span>Logs</span>
            </div>

            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-bold text-slate-900">Logs</h1>
                <div class="flex items-center gap-2">
                    @can('update', $site)
                        @if ($pilotLink = app(\App\Services\PilotApi\PilotLinks::class)->analyseLogs($env, $source))
                            <x-button variant="secondary" icon="lucide:sparkles" :href="$pilotLink" target="_blank" rel="noopener">Analyse with Pilot</x-button>
                        @endif
                    @endcan
                    <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $source, 'lines' => in_array($source, ['access', 'error'], true) ? $lines : null]) }}"
                        class="px-3 py-1.5 text-sm border border-slate-300 rounded-lg hover:bg-slate-50 font-medium">Refresh</a>
                    @if ($source === 'drupal')
                        <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 text-sm bg-purple-600 text-white rounded-lg hover:bg-purple-700 font-medium">Clear
                                cache</button>
                        </form>
                    @endif
                </div>
            </div>

            @include('environments.partials.tabs', ['current' => 'logs'])

            @include('environments.partials.log-sources', ['modal' => false])

            <div class="bg-white rounded-xl border border-slate-200 p-5">
                @include('environments.partials.logs-body')
            </div>
        </div>
    </x-app-layout>
@endif
