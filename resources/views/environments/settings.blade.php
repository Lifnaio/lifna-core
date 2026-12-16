<x-app-layout :title="$site->name . ' · ' . $env->name . ' · Settings'" :currentSite="$site">
    @php
        $isManualDeploy = $env->isManualDeploy();
        $isProduction = $env->isProduction();
        $phpVersion = $env->php_version ?: $site->php_version;
        $phpEndsSoon = in_array($site->php_version, config('lifna.legacy_php_versions', []), true);
        $hasCustomCommands = $env->hasCustomBuildCommands() || $env->hasCustomDeployCommands();
        $hasCustomDomain = filled($env->custom_domain);
        $dnsTone = ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$env->domain_status] ?? 'neutral';
        $sslTone = ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$env->ssl_status] ?? 'neutral';
        $customDomainTarget = parse_url((string) $env->url, PHP_URL_HOST);
        $varRows = $envVarRows ? array_merge($envVarRows['own'], $envVarRows['inherited']) : [];
        $ownVarCount = $envVarRows ? count($envVarRows['own']) : 0;
        $inheritedVarCount = $envVarRows ? count($envVarRows['inherited']) : 0;
        $hasPendingVars = $env->getPendingEnvVarsDecrypted() !== null;

        $row = 'flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8';
        $rowText = 'min-w-0 max-w-xl';
        $rowLabel = 'flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-900';
        $rowHelp = 'mt-0.5 text-sm text-slate-500';
        $rowControl = 'flex shrink-0 flex-wrap items-center gap-2 sm:justify-end';
        $segment =
            'inline-flex min-h-8 items-center gap-1.5 rounded-md px-3 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-purple-500 disabled:cursor-not-allowed';
        $segmentOn = 'bg-white text-slate-950 shadow-sm ring-1 ring-slate-200';
        $segmentOff = 'text-slate-500 hover:text-slate-900 disabled:hover:text-slate-500';
        $select = 'block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700 sm:w-56';
    @endphp

    <x-page-header title="Settings" icon="lucide:sliders-horizontal" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
        ['label' => 'Settings'],
    ]">
        <x-slot:meta><span>How <span class="font-medium text-slate-700">{{ $env->name }}</span> deploys and runs.</span></x-slot:meta>
    </x-page-header>

    @include('environments.partials.feature-modal')

    <div class="mb-6">
        @include('environments.partials.tabs', ['current' => 'settings'])
    </div>

    @unless ($canEdit)
        <x-alert tone="info" class="mb-6">Only the site owner and agency admins can change these settings.</x-alert>
    @endunless

    <div class="grid grid-cols-1 gap-6 pb-12 lg:grid-cols-[220px,minmax(0,1fr)]">
        @include('settings.nav', ['scope' => 'environment'])

        <div class="min-w-0 max-w-4xl space-y-6" data-environment-settings>
            <x-card id="general" class="scroll-mt-6" title="General" :subtitle="ucfirst($env->type) . ' · deploys from the ' . $env->branch . ' branch'" padding="p-0">
                <div class="divide-y divide-slate-100 border-t border-slate-100">
                    <div class="{{ $row }}" data-setting="deploy-mode">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">Deploys</h3>
                            <p class="{{ $rowHelp }}">
                                {{ $isManualDeploy ? 'Pushes to' : 'Every push to' }}
                                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $env->branch }}</code>
                                {{ $isManualDeploy ? 'wait in a queue until someone deploys them.' : 'goes live straight away.' }}
                            </p>
                        </div>
                        <form method="POST" action="{{ route('deployments.deploy-mode', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}">
                            @csrf
                            <div class="inline-flex rounded-lg bg-slate-100 p-1" role="group" aria-label="Deploy mode">
                                <button type="submit" name="deploy_mode" value="auto" aria-pressed="{{ $isManualDeploy ? 'false' : 'true' }}"
                                    class="{{ $segment }} {{ $isManualDeploy ? $segmentOff : $segmentOn }}" @disabled(!$canEdit || !$isManualDeploy)>
                                    <iconify-icon icon="lucide:zap" class="text-sm"></iconify-icon>
                                    Automatic
                                </button>
                                <button type="submit" name="deploy_mode" value="manual" aria-pressed="{{ $isManualDeploy ? 'true' : 'false' }}"
                                    class="{{ $segment }} {{ $isManualDeploy ? $segmentOn : $segmentOff }}" @disabled(!$canEdit || $isManualDeploy)>
                                    <iconify-icon icon="lucide:hand" class="text-sm"></iconify-icon>
                                    Manual
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="{{ $row }}" data-setting="php-version">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">PHP version <x-badge tone="neutral" icon="lucide:layers">Site-wide</x-badge></h3>
                            <p class="{{ $rowHelp }}">A site-wide setting, so every environment runs the same PHP.</p>
                        </div>
                        <div class="{{ $rowControl }}">
                            <x-badge tone="purple">PHP {{ $phpVersion }}</x-badge>
                            @if ($phpEndsSoon)
                                <x-badge tone="warning" icon="lucide:clock">Ends soon</x-badge>
                            @endif
                            @if ($canEdit)
                                <x-button variant="secondary" size="sm" :href="route('sites.settings', ['slug' => $site->slug, 'environment' => $env->slug]) . '#runtime'">Change</x-button>
                            @endif
                        </div>
                    </div>

                    @unless ($isProduction)
                        <div class="{{ $row }}" data-setting="parent">
                            <div class="{{ $rowText }}">
                                <h3 class="{{ $rowLabel }}">Branches from</h3>
                                <p class="{{ $rowHelp }}">Where {{ $env->name }} inherits variables from. Production sits at the top.</p>
                            </div>
                            <form method="POST" action="{{ route('environments.parent', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}">
                                @csrf
                                <label for="parent-environment" class="sr-only">Parent environment</label>
                                <select id="parent-environment" name="source" class="{{ $select }}" onchange="this.form.requestSubmit()"
                                    @disabled(!$canEdit)>
                                    @if (!$env->source)
                                        <option value="" selected disabled>Choose an environment</option>
                                    @endif
                                    @foreach ($parentOptions as $option)
                                        <option value="{{ $option->slug }}" @selected($env->source_environment_id === $option->id)>{{ $option->name }}</option>
                                    @endforeach
                                </select>
                                <noscript><x-button variant="secondary" size="sm">Save</x-button></noscript>
                            </form>
                        </div>
                    @endunless

                </div>
            </x-card>

            <x-card id="build-and-deploy" class="scroll-mt-6" title="Build and runtime"
                subtitle="What runs to ship each release, and what keeps running once it is live." padding="p-0">
                <div class="divide-y divide-slate-100 border-t border-slate-100">
                    <div class="{{ $row }}" data-setting="commands">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">
                                Build and deploy commands
                                <x-badge :tone="$hasCustomCommands ? 'purple' : 'neutral'">{{ $hasCustomCommands ? 'Custom' : 'Defaults' }}</x-badge>
                            </h3>
                            <p class="{{ $rowHelp }}">What runs to build each release, and in the container just before it goes live.</p>
                        </div>
                        <div class="{{ $rowControl }}">
                            <x-button variant="secondary" size="sm" :href="route('environments.commands', [$site->slug, $env->slug])">Configure</x-button>
                        </div>
                    </div>

                    <div id="workers" class="{{ $row }} scroll-mt-6" data-setting="workers">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">
                                Workers and scheduled jobs
                                <x-badge :tone="$workerCount > 0 ? 'purple' : 'neutral'">{{ $workerCount > 0 ? $workerCount . ' set up' : 'None' }}</x-badge>
                            </h3>
                            <p class="{{ $rowHelp }}">Queue workers, long-running processes and jobs that run on a schedule.</p>
                        </div>
                        <div class="{{ $rowControl }}">
                            <x-button variant="secondary" size="sm" :href="route('environments.workers', [$site->slug, $env->slug])">Configure</x-button>
                        </div>
                    </div>
                </div>
            </x-card>

            <x-card id="variables" padding="p-0">
                {{-- Own header: the card's built-in one keeps actions beside the title, which crushes the title on phones. --}}
                <div class="flex flex-col gap-3 px-5 pb-4 pt-5 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold text-slate-900">Environment variables</h3>
                        <p class="mt-0.5 text-sm text-slate-500">Encrypted at rest. Drupal reads them with <code
                                class="rounded bg-slate-100 px-1 font-mono text-xs">getenv()</code>.</p>
                    </div>
                    @if ($canEdit)
                        <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                            <x-button variant="secondary" size="sm" icon="lucide:clipboard-paste" :href="route('environments.env-vars', ['slug' => $site->slug, 'envSlug' => $env->slug, 'mode' => 'bulk'])">Paste .env</x-button>
                            <x-button variant="primary" size="sm" icon="lucide:pencil" :href="route('environments.env-vars', [$site->slug, $env->slug])">Edit
                                variables</x-button>
                        </div>
                    @endif
                </div>

                <div class="border-t border-slate-100" data-setting="variables">
                    @if (!$canEdit)
                        <p class="px-5 py-4 text-sm text-slate-500">Only the site owner and agency admins can see variables.</p>
                    @else
                        @if ($hasPendingVars)
                            <div class="flex flex-col gap-3 border-b border-amber-200 bg-amber-50 px-5 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <p class="flex items-center gap-2 text-sm text-amber-900">
                                    <iconify-icon icon="lucide:hand" class="text-base text-amber-700"></iconify-icon>
                                    Changes are staged and reach {{ $env->name }} on its next deploy.
                                </p>
                                <form method="POST" action="{{ route('environments.apply-pending-env-vars', [$site->slug, $env->slug]) }}">
                                    @csrf
                                    <x-button variant="warning" size="sm">Apply now</x-button>
                                </form>
                            </div>
                        @endif

                        @if (empty($varRows))
                            <div class="flex flex-col items-start gap-1 px-5 py-6 text-sm">
                                <p class="font-semibold text-slate-900">No variables yet</p>
                                <p class="text-slate-500">Add API keys and other secrets here instead of committing them to your repository.</p>
                            </div>
                        @else
                            <ul class="divide-y divide-slate-100">
                                @foreach ($varRows as $var)
                                    <li class="flex flex-col gap-1 px-5 py-3 sm:flex-row sm:items-center sm:gap-6" data-env-var="{{ $var['key'] }}">
                                        <code
                                            class="min-w-0 break-all font-mono text-sm font-medium sm:w-72 sm:shrink-0 {{ $var['editable'] ? 'text-slate-900' : 'text-slate-500' }}">{{ $var['key'] }}</code>
                                        <span class="min-w-0 flex-1 truncate font-mono text-sm text-slate-500">{{ $var['masked'] }}</span>
                                        @if ($var['note'])
                                            <x-badge :tone="str_starts_with($var['note'], 'Overrides') ? 'purple' : 'neutral'">{{ $var['note'] }}</x-badge>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            <p class="border-t border-slate-100 px-5 py-3 text-xs text-slate-500">
                                {{ $ownVarCount }} set on {{ $env->name }}@if ($inheritedVarCount > 0)
                                    , {{ $inheritedVarCount }} inherited
                                @endif. Values set here win over inherited ones.
                            </p>
                        @endif
                    @endif
                </div>
            </x-card>

            @unless ($isProduction)
                <x-card id="custom-domain" class="scroll-mt-6" title="Networking" :subtitle="'How people reach ' . $env->name . '.'" padding="p-0">
                    <div class="divide-y divide-slate-100 border-t border-slate-100">
                        <div class="{{ $row }}" data-setting="custom-domain">
                            <div class="{{ $rowText }}">
                                <h3 class="{{ $rowLabel }}">Custom domain</h3>
                                @if ($hasCustomDomain && $env->domain_status !== 'verified')
                                    <p class="{{ $rowHelp }}">Point a CNAME for <code
                                            class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $env->custom_domain }}</code> at
                                        <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $customDomainTarget }}</code>, then
                                        verify.
                                    </p>
                                    @if (filled($env->domain_check_error))
                                        <p class="mt-1 text-sm text-red-600">{{ $env->domain_check_error }}</p>
                                    @endif
                                @else
                                    <p class="{{ $rowHelp }}">A memorable address for testing or sharing with stakeholders.</p>
                                @endif
                            </div>
                            <div class="{{ $rowControl }}">
                                @if ($hasCustomDomain)
                                    <code class="max-w-[16rem] truncate font-mono text-sm text-slate-700">{{ $env->custom_domain }}</code>
                                    <x-badge :tone="$dnsTone">DNS {{ ucfirst($env->domain_status) }}</x-badge>
                                    <x-badge :tone="$sslTone">SSL {{ ucfirst($env->ssl_status) }}</x-badge>
                                    @if ($canEdit)
                                        @if ($env->domain_status !== 'verified')
                                            <form method="POST" action="{{ route('environments.domain.verify', [$site->slug, $env->slug]) }}">
                                                @csrf
                                                <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                            </form>
                                        @endif
                                        <form method="POST" action="{{ route('environments.domain.remove', [$site->slug, $env->slug]) }}"
                                            onsubmit="return confirm(@js('Remove the custom domain from ' . $env->name . '?'))">
                                            @csrf @method('DELETE')
                                            <x-button variant="ghost" size="sm">Remove</x-button>
                                        </form>
                                    @endif
                                @elseif ($canEdit)
                                    <form method="POST" action="{{ route('environments.domain', [$site->slug, $env->slug]) }}"
                                        class="flex w-full gap-2 sm:w-auto">
                                        @csrf
                                        <label for="custom-domain" class="sr-only">Custom domain</label>
                                        <x-input id="custom-domain" name="custom_domain" placeholder="staging.example.com" required class="sm:w-56" />
                                        <x-button variant="secondary" size="sm" class="shrink-0">Add</x-button>
                                    </form>
                                @else
                                    <span class="text-sm text-slate-500">None</span>
                                @endif
                            </div>
                        </div>
                    </div>
                </x-card>

            @endunless

            @if (!$isProduction && $canEdit)
                <x-card id="danger-zone" class="scroll-mt-6" title="Danger zone" tone="danger" padding="p-0">
                    <div class="divide-y divide-red-100 border-t border-red-100">
                        <div class="{{ $row }}">
                            <div class="{{ $rowText }}">
                                <h3 class="{{ $rowLabel }}">Sanitize database</h3>
                                <p class="{{ $rowHelp }}">Scrub personal data from {{ $env->name }}'s database. This can't be undone.</p>
                            </div>
                            <form method="POST" action="{{ route('environments.sanitize', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}"
                                onsubmit="return confirm(@js('Sanitize ' . $env->name . '? This scrubs personal data from the database and cannot be undone.'))">
                                @csrf
                                <x-button variant="secondary" size="sm" icon="lucide:shield-check">Sanitize</x-button>
                            </form>
                        </div>
                        <div class="{{ $row }}">
                            <div class="{{ $rowText }}">
                                <h3 class="{{ $rowLabel }}">Delete environment</h3>
                                <p class="{{ $rowHelp }}">Takes {{ $env->name }} offline and removes it from this site. This can't be undone.</p>
                            </div>
                            <form method="POST" action="{{ route('environments.destroy', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}"
                                onsubmit="return confirm(@js('Delete ' . $env->name . '? This cannot be undone.'))">
                                @csrf @method('DELETE')
                                <x-button variant="danger" size="sm" icon="lucide:trash-2">Delete</x-button>
                            </form>
                        </div>
                    </div>
                </x-card>
            @endif
        </div>
    </div>
</x-app-layout>
