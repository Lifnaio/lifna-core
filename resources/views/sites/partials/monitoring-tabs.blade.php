{{-- The views of a site's Monitoring page. Logs is its own address because it reads files from the environment. --}}
@php
    $trackErrors ??= config('lifna.error_tracking.enabled');
    $showPerformance ??= app(\App\Services\PerformanceService::class)->enabled();
    $canUpdate ??= auth()->user()?->can('update', $site) ?? false;
    $openIssues ??= 0;
    $hours ??= 24;
    $showUptime ??= false;
@endphp
<x-lifna::tabs label="Monitoring views" class="mb-5">
    @if ($trackErrors)
        <x-lifna::tab :href="route('sites.radar', [$site->slug, 'env' => $env->slug])" :active="$view === 'errors'" :count="$openIssues ?: null" :countLabel="$openIssues . ' open ' . Str::plural('error', $openIssues)">Errors</x-lifna::tab>
    @endif
    @if ($showPerformance)
        <x-lifna::tab :href="route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance', 'hours' => $hours === 24 ? null : $hours])" :active="$view === 'performance'">Performance</x-lifna::tab>
    @endif
    @if ($showUptime)
        <x-lifna::tab :href="route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'uptime', 'hours' => $hours === 24 ? null : $hours])" :active="$view === 'uptime'">Uptime</x-lifna::tab>
    @endif
    @if ($canUpdate)
        <x-lifna::tab :href="route('environments.drupal-logs', [$site->slug, $env->slug])" :active="$view === 'logs'">Logs</x-lifna::tab>
    @endif
</x-lifna::tabs>
