<aside class="space-y-5" aria-label="More about {{ $env->label() }}">
    <x-lifna::card>
        <h2 class="text-sm font-semibold text-fg">Look closer</h2>
        <ul class="mt-2 space-y-1 text-sm" data-look-closer>
            @foreach ($lookCloser as $link)
                <li><a href="{{ $link['url'] }}"
                        @if ($link['external'] ?? false) target="_blank" rel="noopener" aria-label="{{ $link['label'] }} (opens in a new tab)" @endif
                        class="flex min-h-9 items-center gap-2 rounded-md px-2 text-fg hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                        @if ($link['brand'] ?? null)
                        <x-lifna::brand-logo :brand="$link['brand']" size="sm" />@else<iconify-icon icon="{{ $link['icon'] }}" class="text-fg-muted"
                                aria-hidden="true"></iconify-icon>
                            @endif{{ $link['label'] }}@if ($link['external'] ?? false)
                                <iconify-icon icon="lucide:external-link" class="ml-auto text-xs text-fg-subtle" aria-hidden="true"></iconify-icon>
                            @endif
                    </a></li>
            @endforeach
        </ul>
    </x-lifna::card>

    <x-lifna::card>
        <h2 class="text-sm font-semibold text-fg">Health</h2>
        <ul class="mt-3 space-y-2 text-sm">
            <li class="flex items-start gap-2"><x-lifna::status-dot :tone="$backupTone" :label="$backupMessage" /><span
                    class="text-fg-muted">{{ $backupMessage }}</span></li>
            <li class="flex items-start gap-2"><x-lifna::status-dot :tone="$failedDeployTone" :label="$failedDeployMessage" /><span
                    class="text-fg-muted">{{ $failedDeployMessage }}</span></li>
            <li class="flex items-start gap-2"><x-lifna::status-dot :tone="$securityUpdatesTone" :label="$securityUpdatesMessage" /><span
                    class="text-fg-muted">{{ $securityUpdatesMessage }}</span></li>
        </ul>
    </x-lifna::card>

    @if ($performance !== null && $performance['requests'] > 0)
        <x-lifna::card data-performance-summary>
            <div class="flex items-baseline justify-between gap-2">
                <h2 class="text-sm font-semibold text-fg">Performance</h2>
                <x-lifna::link :href="route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance'])" class="text-xs">Details</x-lifna::link>
            </div>
            <p class="text-xs text-fg-muted">Last 24 hours</p>
            <dl class="mt-3 grid grid-cols-3 gap-2 text-sm">
                <div>
                    <dt class="text-xs text-fg-muted">Median</dt>
                    <dd class="font-medium tabular-nums text-fg">{{ \App\Services\PerformanceService::formatDuration($performance['p50_ms']) }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">p95</dt>
                    <dd class="font-medium tabular-nums text-fg">{{ \App\Services\PerformanceService::formatDuration($performance['p95_ms']) }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Requests</dt>
                    <dd class="font-medium tabular-nums text-fg">{{ number_format($performance['requests']) }}</dd>
                </div>
            </dl>
            @if (($performance['slowest'][0] ?? null) !== null)
                <p class="mt-3 truncate text-xs text-fg-muted">Slowest page: <span class="font-mono">{{ $performance['slowest'][0]['path'] }}</span>
                    ({{ \App\Services\PerformanceService::formatDuration($performance['slowest'][0]['avg_ms']) }} avg)</p>
            @endif
        </x-lifna::card>
    @endif

    @php
        $cliTarget = $site->slug . '.' . $env->slug;
        $connectionCommands = array_filter([
            'Clone the repository' => $site->git_repository_url ? 'git clone ' . $site->git_repository_url . '.git' : null,
            'Open a shell' => $canEdit ? 'lifna shell ' . $cliTarget : null,
            'Run Drush' => $canEdit ? 'lifna drush ' . $cliTarget . ' status' : null,
            'Download the database' => $canEdit ? 'lifna db pull ' . $cliTarget : null,
        ]);
    @endphp
    @if ($connectionCommands !== [])
        <x-lifna::card data-connection-commands>
            <h2 class="text-sm font-semibold text-fg">Work on it locally</h2>
            <div class="mt-3 space-y-3">
                @foreach ($connectionCommands as $label => $command)
                    @if ($loop->index === 1)
                        {{-- One command up front, like the mockup; the rest stay a click away. --}}
                        <details class="group space-y-3" data-more-commands>
                            <summary class="inline-flex cursor-pointer list-none items-center gap-1 text-xs font-semibold text-fg-muted hover:text-fg">
                                <iconify-icon icon="lucide:chevron-right" class="text-xs transition-transform group-open:rotate-90"
                                    aria-hidden="true"></iconify-icon>
                                {{ count($connectionCommands) - 1 }} more {{ count($connectionCommands) === 2 ? 'command' : 'commands' }}
                            </summary>
                    @endif
                    <div>
                        <p class="mb-1 text-xs text-fg-muted">{{ $label }}</p>
                        <div class="flex items-center gap-2 rounded-md border border-line bg-subtle px-2 py-1.5 font-mono text-xs text-fg">
                            <code class="min-w-0 flex-1 break-all">{{ $command }}</code>
                            <button type="button" data-copy-command="{{ $command }}"
                                class="shrink-0 rounded p-1 text-fg-muted hover:bg-surface hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent"
                                aria-label="Copy the {{ Str::lower($label) }} command"><iconify-icon icon="lucide:copy"></iconify-icon></button>
                        </div>
                    </div>
                    @if ($loop->last && $loop->count > 1)
                        </details>
                    @endif
                @endforeach
                @if ($canEdit)
                    <p class="text-xs text-fg-muted">Needs the Lifna CLI: <code class="font-mono">brew install lifnaio/tap/lifna</code>, then <code
                            class="font-mono">lifna login</code>.
                        <x-lifna::link href="https://github.com/Lifnaio/lifna-cli#install" target="_blank" rel="noopener">Other ways to install</x-lifna::link>
                    </p>
                @endif
            </div>
        </x-lifna::card>
    @endif

    <x-lifna::card>
        <h2 class="text-sm font-semibold text-fg">Runtime</h2>
        <dl class="mt-3 grid grid-cols-2 gap-2 text-sm">
            @foreach (['PHP' => $currentPhp, 'Database' => 'MariaDB', 'Valkey' => $site->redis_enabled ? 'On' : 'Off', 'Meilisearch' => $site->meilisearch_enabled ? 'On' : 'Off', 'RabbitMQ' => $site->rabbitmq_enabled ? 'On' : 'Off', 'Email' => 'Lifna relay'] as $label => $value)
                <div>
                    <dt class="text-xs text-fg-muted">{{ $label }}</dt>
                    <dd class="font-medium text-fg">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-lifna::card>
</aside>
