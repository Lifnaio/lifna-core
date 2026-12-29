@inject('shellTokens', 'App\Services\ShellTokenService')
@php
    $activeAction = $env
        ->actions()
        ->whereIn('status', ['pending', 'running'])
        // A console command reports in the Console section, and does not stop you deploying.
        ->where('type', '!=', \App\Services\ConsoleCommandService::ACTION_TYPE)
        ->latest('id')
        ->first();
    $activeActionId = $activeAction?->id;
    $hasActiveAction = (bool) $activeAction;
    $isWorking = in_array($env->status, ['syncing', 'deploying', 'provisioning'], true) || $hasActiveAction;

    $envDiff = $env->envVarPendingDiff();
    $hasPendingEnv = $env->getPendingEnvVarsDecrypted() !== null;
    $pendingEnvChangeCount = count($envDiff['added']) + count($envDiff['changed']) + count($envDiff['removed']);
    $queued = $env->pendingDeployments()->with('triggeredBy')->get();
    // Over-fetch so collapsed cron runs don't leave the card short of entries.
    $activity = app(\App\Services\ActivityTimeline::class)->collapse(
        $env
            ->actions()
            ->with(['user', 'environment', 'site'])
            ->when($activeActionId, fn($query) => $query->whereKeyNot($activeActionId))
            ->take(30)
            ->get(),
        6,
    );

    $lastError = $env->actions()->where('status', 'failed')->latest('id')->first();
    $currentErrorMessage = $env->status === 'failed' ? ($env->health_message ?: ($lastError?->message ?: $lastError?->activity_title)) : null;
    $isManualDeploy = $env->isManualDeploy();
    $showCurrentError = filled($currentErrorMessage);
    $showLastErrorLink = (bool) $lastError;
    $lastErrorUrl = $lastError ? route('actions.show', [$site->slug, $lastError->id]) : '#';
    $latestDeployment = $showCurrentError ? \App\Models\Deployment::where('environment_id', $env->id)->latest('id')->first() : null;
    $pilotFixLink =
        $latestDeployment && auth()->user()?->can('update', $site) ? app(\App\Services\PilotApi\PilotLinks::class)->fixDeployment($latestDeployment) : null;
    $syncWarning = session('sync_warning');
    $syncSource = session('sync_source');
    $syncMode = session('sync_mode', 'full');
    $primaryActionLabel = match (true) {
        $env->status === 'deploying' => 'Deploying…',
        $env->status === 'syncing' => 'Syncing…',
        $env->status === 'provisioning' => 'Provisioning…',
        $hasActiveAction && $activeAction->type === 'cron' => 'Running cron…',
        $hasActiveAction && $activeAction->type === 'cache_clear' => 'Clearing cache…',
        $hasActiveAction && $activeAction->type === 'backup' => 'Backing up…',
        $hasActiveAction && $activeAction->type === 'restore' => 'Restoring…',
        $hasActiveAction => 'Working…',
        default => 'Deploy',
    };
@endphp

<x-app-layout :title="$env->label() . ' · ' . $site->name" :currentSite="$site" :currentEnvironment="$env">
    @if ($isWorking && !$hasActiveAction)
        <script>
            window.lifnaAutoRefreshSeconds = 8;
        </script>
    @endif

    @if ($canEdit)
        <form id="clear-cache-{{ $env->slug }}" method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}" class="hidden">
            @csrf
        </form>
        <form id="run-cron-{{ $env->slug }}" method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}" class="hidden">
            @csrf
        </form>
        <form id="admin-login-{{ $env->slug }}" method="POST" action="{{ route('environments.admin-login', [$site->slug, $env->slug]) }}" class="hidden"
            data-admin-login-form>
            @csrf
        </form>
    @endif

    @php
        $envKind = match ($env->type) {
            'production' => 'The live site. Changes here reach your visitors.',
            'preview' => 'A temporary copy for one branch. Safe to change.',
            default => 'A copy of the site that follows the ' . $env->branch . ' branch. Safe to change.',
        };
        $settingsLink = fn(string $tab) => route('sites.settings', [$site->slug, 'tab' => $tab, 'env' => $env->slug]);
        $lookCloser = array_filter([
            ['url' => route('sites.radar', [$site->slug, 'env' => $env->slug]), 'icon' => 'lucide:scroll-text', 'label' => 'Logs and errors'],
            $performance !== null
                ? [
                    'url' => route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance']),
                    'icon' => 'lucide:gauge',
                    'label' => 'Performance',
                ]
                : null,
            ['url' => route('sites.backups', [$site->slug, 'env' => $env->slug]), 'icon' => 'lucide:archive', 'label' => 'Backups'],
            $canEdit ? ['url' => $settingsLink('variables'), 'icon' => 'lucide:key-round', 'label' => 'Variables and secrets'] : null,
            $canEdit ? ['url' => $settingsLink('workers'), 'icon' => 'lucide:cog', 'label' => 'Workers and jobs'] : null,
            $canEdit ? ['url' => $settingsLink('build'), 'icon' => 'lucide:hammer', 'label' => 'Build and deploy'] : null,
            $site->git_repository_url
                ? ['url' => $site->git_repository_url, 'icon' => 'lucide:github', 'brand' => 'github', 'label' => 'Repository on GitHub', 'external' => true]
                : null,
        ]);
        $pickerLabels = ['production' => 'Production', 'development' => 'Test', 'preview' => 'Preview'];
        $pickerName = fn($other) => ($pickerLabels[$other->type] ?? ucfirst((string) $other->type)) . ($other->isProduction() ? '' : ': ' . $other->name);
        // The badge beside the address says what kind it is, so a preview is titled by its own name alone.
        $envTitle = match (true) {
            $env->type === 'preview' => $env->name,
            $env->isProduction() || in_array(strtolower((string) $env->name), ['develop', 'development', 'test', 'main'], true) => $pickerLabels[$env->type] ??
                ucfirst((string) $env->type),
            default => $pickerName($env),
        };
        $pickerItems = $environments->contains('id', $env->id) ? $environments : $environments->concat([$env]);
        $kinds = [
            'production' => ['Live site', 'lucide:globe', 'neutral'],
            'preview' => ['Preview', 'lucide:git-pull-request', 'info'],
            'update' => ['Security update', 'lucide:shield-check', 'neutral'],
        ];
        $kindOf = fn($other) => $kinds[$other->type] ?? ['Test', 'lucide:flask-conical', 'neutral'];
        [$kindLabel, $kindIcon, $kindTone] = $kindOf($env);
        $envHost = parse_url((string) $env->url, PHP_URL_HOST) ?: $env->url;
        $liveConsole = $shellTokens->isConfigured();
        $currentPhp = $env->phpVersion();
        $phpEndsSoon = in_array($currentPhp, config('lifna.legacy_php_versions', []), true);
        $hasCustomDomain = filled($env->custom_domain);
        $customDomainTarget = parse_url((string) $env->url, PHP_URL_HOST);
        $envStats = app(\App\Services\SiteOverview::class)->environmentStats($site, $env);
        $settingRow = 'flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between sm:gap-8';
    @endphp

    <x-page-header :title="$envTitle" :subtitle="$envKind" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Environments', 'url' => route('sites.environments', $site->slug)],
        [
            'label' => $envTitle,
            'items' => $pickerItems
                ->map(
                    fn($other) => [
                        'label' => $other->label(),
                        'url' => route('environments.show', [$site->slug, $other->slug]),
                        'meta' => $kindOf($other)[0] . ($other->branch === $other->label() ? '' : ' · ' . $other->branch),
                        'active' => $other->id === $env->id,
                    ],
                )
                ->all(),
        ],
    ]">
        <x-slot:meta>
            <x-lifna::badge :tone="$kindTone" :icon="$kindIcon">{{ $kindLabel }}</x-lifna::badge>
            @if (filled($envHost))
                <span class="inline-flex min-w-0 items-center gap-1">
                    <span class="break-all font-mono text-xs" data-environment-address>{{ $envHost }}</span>
                    <button type="button" data-copy-command="{{ $env->url }}"
                        class="inline-flex shrink-0 rounded p-1 text-fg-muted hover:bg-subtle hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent"
                        aria-label="Copy the address"><iconify-icon icon="lucide:copy"></iconify-icon></button>
                </span>
            @endif
            @if ($env->autoStopsAt())
                <span class="inline-flex items-center gap-1" data-preview-stops-at><iconify-icon icon="lucide:timer" aria-hidden="true"></iconify-icon> stops at
                    {{ $env->autoStopsAt()->format('H:i M j') }}</span>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            @if ($env->server_path)
                <x-lifna::button variant="secondary" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $env->slug])" target="_blank" rel="noopener">Visit</x-lifna::button>
            @endif
            @if ($canEdit && $env->server_path)
                <x-lifna::button variant="secondary" type="submit" icon="lucide:log-in" form="admin-login-{{ $env->slug }}">Admin login</x-lifna::button>
            @endif
            @if ($env->isPreview() && $env->status === 'paused')
                @can('update', $site)
                    <form method="POST" action="{{ route('environments.start', [$site->slug, $env->slug]) }}">
                        @csrf
                        <x-lifna::button type="submit" icon="lucide:play">Start preview</x-lifna::button>
                    </form>
                @endcan
            @else
                @can('deploy', $site)
                    <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}" data-deploy-form data-primary-deploy-form>
                        @csrf
                        <x-lifna::button type="submit" :icon="$hasActiveAction ? 'lucide:loader-2' : 'lucide:rocket'" :disabled="$hasActiveAction">{{ $primaryActionLabel }}</x-lifna::button>
                    </form>
                @endcan
            @endif
            @if ($canEdit)
                <x-lifna::dropdown id="env-more" icon="lucide:ellipsis" :ariaLabel="'More actions for ' . $env->label()" align="right" variant="secondary">
                    <x-lifna::dropdown-item icon="lucide:terminal" href="#console">Open console</x-lifna::dropdown-item>
                    <x-lifna::dropdown-item icon="lucide:database" href="#database">Query the database</x-lifna::dropdown-item>
                    <x-lifna::dropdown-item icon="lucide:copy" href="#copy-data">Copy data from…</x-lifna::dropdown-item>
                    <x-lifna::dropdown-item icon="lucide:clock" data-submit-form="run-cron-{{ $env->slug }}">Run cron now</x-lifna::dropdown-item>
                    <x-lifna::dropdown-item icon="lucide:eraser" data-submit-form="clear-cache-{{ $env->slug }}">Clear caches</x-lifna::dropdown-item>
                </x-lifna::dropdown>
            @endif
        </x-slot:actions>
    </x-page-header>

    @include('components.partials.auto-submit')

    <x-lifna::stats class="mb-6" :items="$envStats" />

    @if ($showCurrentError)
        <x-lifna::alert tone="danger" title="Something needs fixing" :live="false" class="mb-6">
            {{ $currentErrorMessage }}
            @if ($showLastErrorLink || $pilotFixLink)
                <x-slot:actions>
                    @if ($showLastErrorLink)
                        <x-lifna::button size="sm" variant="secondary" :href="$lastErrorUrl">View the log</x-lifna::button>
                    @endif
                    @if ($pilotFixLink)
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:sparkles" :href="$pilotFixLink" target="_blank"
                            rel="noopener">{{ __('Fix with Pilot') }}</x-lifna::button>
                    @endif
                </x-slot:actions>
            @endif
        </x-lifna::alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-8">
            <div data-live-action-slot @if (!$hasActiveAction) hidden @endif>
                @if ($hasActiveAction)
                    <x-live-action-strip :action="$activeAction" :site="$site" />
                @endif
            </div>

            @if ($hasPendingEnv && $pendingEnvChangeCount > 0)
                <x-lifna::alert tone="warning" :title="$pendingEnvChangeCount . ' variable ' . Str::plural('change', $pendingEnvChangeCount) . ' waiting for the next release'" :live="false">
                    {{ implode(', ', array_merge($envDiff['added'], $envDiff['changed'], $envDiff['removed'])) }}
                    @if ($canEdit)
                        <x-slot:actions><x-lifna::button size="sm" variant="secondary" :href="$settingsLink('variables')">Review in Variables and
                                secrets</x-lifna::button></x-slot:actions>
                    @endif
                </x-lifna::alert>
            @endif

            <section aria-labelledby="activity-h">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
                    <h2 id="activity-h" class="text-sm font-semibold text-fg">Recent activity</h2>
                    <x-lifna::link :href="route('actions.index', $site->slug)" class="text-sm">All activity</x-lifna::link>
                </div>
                <div data-deployment-queue data-poll-url="{{ route('deployments.queue-status', [$site->slug, $env->slug]) }}">
                    @include('environments.partials.deployment-queue', [
                        'queued' => $queued,
                        'deployInProgress' => $hasActiveAction && $activeAction->type === 'deploy',
                    ])
                </div>
                <div class="divide-y divide-line rounded-card border border-line bg-surface px-4">
                    @forelse ($activity as $entry)
                        @include('environments.partials.activity-row', ['action' => $entry['action'], 'runs' => $entry['runs']])
                    @empty
                        <x-lifna::empty-state icon="lucide:activity" title="No activity yet" description="Deploys, copies and cron runs show up here." />
                    @endforelse
                </div>
            </section>

            @if ($canEdit)
                <section aria-labelledby="tools-h">
                    <h2 id="tools-h" class="mb-3 text-sm font-semibold text-fg">Tools</h2>
                    <div class="space-y-3" data-environment-tools>
                        <x-lifna::disclosure id="console" title="Console" summary="Run Drush, Composer and other commands">
                            <div class="p-4 sm:p-5">
                                @include('environments.partials.console-content')
                            </div>
                        </x-lifna::disclosure>
                        <x-lifna::disclosure id="database" title="Database console" :summary="'Run SQL on ' . ($env->isProduction() ? 'the live' : 'its own') . ' database'">
                            <div class="p-4 sm:p-5">
                                @include('environments.partials.db-console-content', compact('site', 'env'))
                            </div>
                        </x-lifna::disclosure>
                        <x-lifna::disclosure id="copy-data" title="Copy data" summary="Bring in code, database or files from another environment"
                            :open="filled($syncWarning)">
                            <div class="p-4 sm:p-5">
                                @if (filled($syncWarning))
                                    <x-lifna::alert tone="warning" :live="false" class="mb-4">
                                        {{ $syncWarning }}
                                        <x-slot:actions>
                                            <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}">
                                                @csrf
                                                <input type="hidden" name="source" value="{{ $syncSource }}">
                                                <input type="hidden" name="mode" value="{{ $syncMode }}">
                                                <input type="hidden" name="confirmed" value="1">
                                                <x-lifna::button size="sm" variant="warning" type="submit">I understand, copy it</x-lifna::button>
                                            </form>
                                        </x-slot:actions>
                                    </x-lifna::alert>
                                @endif
                                <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" @class(['hidden' => filled($syncWarning), 'space-y-4'])>
                                    @csrf
                                    <div class="grid gap-4 sm:grid-cols-2">
                                        <div>
                                            <x-lifna::label for="sync-source">Copy from</x-lifna::label>
                                            <x-lifna::select id="sync-source" name="source">
                                                @foreach ($environments->where('id', '!=', $env->id) as $other)
                                                    <option value="{{ $other->slug }}">{{ $other->label() }}</option>
                                                @endforeach
                                            </x-lifna::select>
                                        </div>
                                        <div>
                                            <x-lifna::label for="sync-mode">What to copy</x-lifna::label>
                                            <x-lifna::select id="sync-mode" name="mode">
                                                <option value="full">Code, database and files</option>
                                                <option value="data">Database and files only</option>
                                                <option value="code">Code (Composer) only</option>
                                            </x-lifna::select>
                                        </div>
                                    </div>
                                    <p class="text-xs text-fg-muted">
                                        @if ($env->isProduction())
                                            Copying into Production can overwrite live code, the database or files. Check the source first.
                                        @else
                                            This replaces what {{ $env->label() }} has now. Lifna removes personal data after copying from Production.
                                        @endif
                                    </p>
                                    <div class="flex justify-end">
                                        <x-lifna::button type="submit" icon="lucide:copy"
                                            :disabled="$hasActiveAction">{{ $hasActiveAction ? 'Working…' : 'Copy into ' . $env->label() }}</x-lifna::button>
                                    </div>
                                </form>
                            </div>
                        </x-lifna::disclosure>
                    </div>
                </section>
            @endif

            @include('environments.partials.show-settings')
        </div>

        @include('environments.partials.show-aside')
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const actionSlot = document.querySelector('[data-live-action-slot]');

            document.addEventListener('lifna:action-complete', () => window.location.reload());

            const showDeployInProgress = () => {
                const primaryButton = document.querySelector('[data-primary-deploy-form] button[type="submit"]');
                if (primaryButton) {
                    primaryButton.setAttribute('disabled', 'disabled');
                    primaryButton.innerHTML = '<iconify-icon icon="lucide:loader-2" class="text-base animate-spin"></iconify-icon> Deploying…';
                }
                document.querySelectorAll('[data-deployment-queue] [data-deploy-form] button[type="submit"]').forEach(button => {
                    button.setAttribute('disabled', 'disabled');
                    button.textContent = 'Deploy in progress';
                });
            };

            // Delegated because the queued-deploy card is re-rendered by the queue poller.
            document.addEventListener('submit', async event => {
                const deployForm = event.target.closest?.('[data-deploy-form]');
                if (!deployForm || !actionSlot) return;
                event.preventDefault();

                const button = deployForm.querySelector('button[type="submit"]');
                const originalContent = button?.innerHTML;
                button?.setAttribute('disabled', 'disabled');

                try {
                    const response = await fetch(deployForm.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                        },
                    });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Could not queue the deployment.');

                    actionSlot.innerHTML = payload.status_html;
                    actionSlot.hidden = false;
                    const panel = actionSlot.querySelector('[data-live-action]');
                    showDeployInProgress();
                    panel?.scrollIntoView({
                        block: 'nearest',
                        behavior: 'smooth'
                    });
                    panel?.focus({
                        preventScroll: true
                    });
                    window.lifnaPollLiveAction?.(panel);
                } catch (error) {
                    button?.removeAttribute('disabled');
                    if (button && originalContent) button.innerHTML = originalContent;
                    window.alert(error instanceof Error ? error.message : 'Could not queue the deployment.');
                }
            });

            const adminLoginForm = document.querySelector('[data-admin-login-form]');
            adminLoginForm?.addEventListener('submit', async event => {
                event.preventDefault();

                const failed = 'Could not create a Drupal admin login link. Check the environment health and try again.';
                const targetTab = window.open('', '_blank');
                const showInTab = text => {
                    const paragraph = targetTab.document.createElement('p');
                    paragraph.style.cssText = 'font-family: system-ui, sans-serif; padding: 2rem;';
                    paragraph.textContent = text;
                    targetTab.document.body.replaceChildren(paragraph);
                };
                if (targetTab) {
                    targetTab.opener = null;
                    showInTab('Signing you in to Drupal…');
                }
                const token = document.querySelector('meta[name="csrf-token"]')?.content;

                try {
                    const response = await fetch(adminLoginForm.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': token,
                        },
                    });
                    // A gateway error page is HTML, so an unreadable body counts as a failure without its own message.
                    const payload = await response.json().catch(() => ({}));

                    if (!response.ok || !payload.url) {
                        throw new Error(payload.message || failed);
                    }

                    if (targetTab) {
                        targetTab.location.replace(payload.url);
                    } else {
                        window.location.href = payload.url;
                    }
                } catch (error) {
                    const message = error instanceof Error && !(error instanceof TypeError) ? error.message : failed;
                    if (targetTab && !targetTab.closed) {
                        showInTab(message);
                    } else {
                        window.alert(message);
                    }
                }
            });

            // The menu and older links point at tools that start folded, and a browser only opens those for a link to something inside.
            const openTool = hash => {
                const tool = hash.length > 1 ? document.getElementById(hash.slice(1)) : null;
                if (!(tool instanceof HTMLDetailsElement)) return;
                tool.open = true;
                tool.scrollIntoView({
                    block: 'start'
                });
                tool.querySelector('textarea, [data-shell-open]')?.focus({
                    preventScroll: true
                });
            };
            openTool(window.location.hash);
            window.addEventListener('hashchange', () => openTool(window.location.hash));
            document.addEventListener('click', event => {
                const link = event.target.closest('a[href^="#"]');
                // Following the same link twice changes no hash, so it needs opening here.
                if (link && link.getAttribute('href') === window.location.hash) openTool(window.location.hash);
            });

            document.querySelectorAll('[data-copy-command]').forEach(button => {
                button.addEventListener('click', async () => {
                    const label = button.getAttribute('aria-label') || 'Copy';
                    try {
                        await navigator.clipboard.writeText(button.dataset.copyCommand || '');
                        button.setAttribute('aria-label', 'Copied');
                        button.innerHTML = '<iconify-icon icon="lucide:check" class="text-base"></iconify-icon>';
                        window.setTimeout(() => {
                            button.setAttribute('aria-label', label);
                            button.innerHTML = '<iconify-icon icon="lucide:copy" class="text-base"></iconify-icon>';
                        }, 1500);
                    } catch (error) {
                        window.alert('Could not copy it.');
                    }
                });
            });

            const queue = document.querySelector('[data-deployment-queue]');
            if (!queue) return;

            let pollTimer;

            const scheduleQueueRefresh = () => {
                window.clearTimeout(pollTimer);
                pollTimer = window.lifnaWhenAwake(refreshQueue, 5000);
            };

            const refreshQueue = async () => {
                try {
                    const response = await fetch(queue.dataset.pollUrl, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Accept': 'text/html',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (response.ok) {
                        const html = await response.text();
                        if (queue.innerHTML.trim() !== html.trim()) {
                            queue.innerHTML = html;
                        }
                    }
                } catch (error) {
                    // Keep the current queue visible and try again on the next interval.
                }

                scheduleQueueRefresh();
            };

            document.addEventListener('visibilitychange', () => {
                if (document.hidden) {
                    window.clearTimeout(pollTimer);
                } else {
                    refreshQueue();
                }
            });

            refreshQueue();
        });
    </script>

    @includeWhen($canEdit && $liveConsole, 'environments.partials.shell-modal')
    @include('sites.partials.auto-refresh')
</x-app-layout>
