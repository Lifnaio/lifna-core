<x-app-layout title="Backups" :currentSite="$site">
    <x-page-header title="Backups" subtitle="Copies of the database and files you can restore from." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Backups'],
    ]" />

    @if (!$env)
        <x-card>
            <x-empty-state icon="lucide:archive" title="No environments yet" :level="2"
                description="Backups appear here once the site has an environment to back up." />
        </x-card>
    @else
        @include('components.partials.environment-picker', ['environments' => $environments, 'env' => $env])

        <dl class="mb-6 grid divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface sm:grid-cols-2 sm:divide-x sm:divide-y-0 lg:grid-cols-4"
            data-backup-summary>
            <div class="p-4">
                <dt class="text-xs text-fg-muted">Last successful backup</dt>
                <dd class="mt-1 font-mono text-lg text-fg">{{ $summary['last']?->created_at->diffForHumans() ?? 'None yet' }}</dd>
                @if ($summary['last'])
                    <dd class="mt-0.5 text-xs text-fg-muted">
                        {{ $summary['last']->created_at->format('j M Y, H:i') }}{{ $summary['last']->verified_at ? ' · verified' : '' }}</dd>
                @endif
            </div>
            <div class="p-4">
                <dt class="text-xs text-fg-muted">Next scheduled backup</dt>
                @if ($summary['next'])
                    <dd class="mt-1 font-mono text-lg text-fg">{{ $summary['next']->format('j M, H:i') }}</dd>
                    <dd class="mt-0.5 text-xs text-fg-muted">every night, {{ config('app.timezone') }} time</dd>
                @else
                    <dd class="mt-1 font-mono text-lg text-fg">On demand</dd>
                    <dd class="mt-0.5 text-xs text-fg-muted">only Production is backed up every night</dd>
                @endif
            </div>
            <div class="p-4">
                <dt class="text-xs text-fg-muted">Restore points</dt>
                <dd class="mt-1 font-mono text-lg text-fg">{{ $summary['count'] }}</dd>
                @if ($summary['oldest'])
                    <dd class="mt-0.5 text-xs text-fg-muted">oldest {{ $summary['oldest']->created_at->format('j M Y') }}</dd>
                @endif
            </div>
            <div class="p-4">
                <dt class="text-xs text-fg-muted">Retention policy</dt>
                {{-- Read from the configured policy, never fixed text. --}}
                <dd class="mt-1 text-sm text-fg">
                    @foreach (['daily' => ['day', 'Daily'], 'weekly' => ['week', 'Weekly'], 'monthly' => ['month', 'Monthly']] as $tier => [$unit, $label])
                        @if (!empty($summary['retention'][$tier]))
                            <span
                                class="block">{{ $label . ' kept for ' . $summary['retention'][$tier] . ' ' . str($unit)->plural($summary['retention'][$tier]) }}</span>
                        @endif
                    @endforeach
                </dd>
            </div>
        </dl>

        @include('backups._content', compact('site', 'env', 'backups'))
    @endif
</x-app-layout>
