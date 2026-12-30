@php
    $source ??= 'drupal';
    $lines ??= 100;
    $pending ??= false;
@endphp
@if (request()->boolean('fragment'))
    @include('environments.partials.logs-body')
@elseif (request()->boolean('modal'))
    <div class="space-y-4">
        @include('environments.partials.log-sources', ['modal' => true])
        @include('environments.partials.logs-body')
    </div>
@else
    @php
        $pickerEnvironments = $site
            ->environments()
            ->where('type', '!=', 'update')
            ->get()
            ->sortBy(fn($candidate) => [$candidate->isProduction() ? 0 : ($candidate->type === 'development' ? 1 : 2), $candidate->name])
            ->values();
        $refreshUrl = route('environments.drupal-logs', [
            $site->slug,
            $env->slug,
            'log' => $source === 'drupal' ? null : $source,
            'lines' => in_array($source, ['access', 'error'], true) ? $lines : null,
        ]);
    @endphp
    <x-app-layout :title="'Logs — ' . $site->name" :currentSite="$site">
        <x-page-header title="Monitoring" subtitle="How the site is performing, what is going wrong and the logs behind it." :breadcrumbs="[
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Monitoring', 'url' => route('sites.radar', [$site->slug, 'env' => $env->slug])],
            ['label' => 'Logs'],
        ]" />

        @include('components.partials.environment-picker', [
            'environments' => $pickerEnvironments,
            'env' => $env,
            'keep' => array_filter(['log' => $source === 'drupal' ? null : $source]),
        ])

        @include('sites.partials.monitoring-tabs', [
            'view' => 'logs',
            'openIssues' => collect(app(\App\Services\RadarService::class)->overview($site))->firstWhere('env.id', $env->id)['open_issues'] ?? 0,
            'showUptime' => $env->isProduction() && app(\App\Services\UptimeMonitorService::class)->enabled(),
        ])

        <section aria-labelledby="logs-h" data-environment-logs>
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 id="logs-h" class="text-sm font-semibold text-fg">{{ \App\Services\EnvironmentLogService::SOURCES[$source]['label'] }} log on
                    {{ $env->label() }}</h2>
                <div class="flex items-center gap-2">
                    @can('update', $site)
                        @if ($pilotLink = app(\App\Services\PilotApi\PilotLinks::class)->analyseLogs($env, $source))
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:sparkles" :href="$pilotLink" target="_blank"
                                rel="noopener">{{ __('Analyse with Pilot') }}</x-lifna::button>
                        @endif
                    @endcan
                    <x-lifna::button size="sm" variant="secondary" icon="lucide:refresh-cw" :href="$refreshUrl">Refresh</x-lifna::button>
                    @if ($source === 'drupal')
                        <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                            <x-lifna::button size="sm" variant="secondary" type="submit" icon="lucide:eraser">Clear caches</x-lifna::button>
                            @csrf
                        </form>
                    @endif
                </div>
            </div>
            <div class="mb-4">
                @include('environments.partials.log-sources', ['modal' => false])
            </div>
            <x-lifna::card>
                @if ($pending)
                    @include('environments.partials.logs-pending')
                @else
                    @include('environments.partials.logs-body')
                @endif
            </x-lifna::card>
        </section>
    </x-app-layout>
@endif
