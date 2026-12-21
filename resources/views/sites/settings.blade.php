@php
    $accessAllowedIps = $site->accessAllowedIps();
    $accessAllowedIpsText = old('access_allowed_ips', implode("\n", $accessAllowedIps));
    $accessRestricted = count($accessAllowedIps) > 0;
    $bunnyService = app(\App\Services\BunnyCdnService::class);
    $bunnyConfigured = $bunnyService->configured();
    $bunnyOrigin = $bunnyService->originUrl($site);
    $buildStepCounts = collect(\App\Models\Site::BUILD_STEP_TYPES)->map(
        fn($label, $type) => count(\App\Services\EnvironmentCommandService::lines($site->buildStepsFor($type))),
    );
    $buildStepTab = collect(\App\Models\Site::BUILD_STEP_TYPES)->keys()->first(fn($type) => $errors->has("build_steps.{$type}")) ?? 'production';
    $customDomainTarget = $site->hasBunnyCdn() && $site->bunnyDnsTarget() ? $site->bunnyDnsTarget() : $site->slug . '.' . $site->siteDomain();
    $siteDomains = $site->domains;
    if ($siteDomains->isEmpty() && $site->custom_domain) {
        $siteDomains = collect([
            (object) [
                'id' => null,
                'domain' => $site->custom_domain,
                'is_primary' => true,
                'verified' => $site->custom_domain_verified,
                'domain_status' => $site->domain_status,
                'ssl_status' => $site->ssl_status,
                'check_error' => $site->domain_check_error,
                'last_checked_at' => $site->domain_last_checked_at,
            ],
        ]);
    }
    $domainsNeedingDns = $siteDomains->filter(fn($domain) => $domain->domain_status !== 'verified');
    $domainsNeedingDnsLabel = $domainsNeedingDns->count() === 1 ? '1 domain needs DNS' : $domainsNeedingDns->count() . ' domains need DNS';
    $emailSummary = !$site->email_sending_enabled ? 'Off' : ($site->email_use_platform_relay ? 'Lifna relay' : 'Custom SMTP');
    $sectionGroups = [
        'General' => [
            ['id' => 'site-details', 'label' => 'Site details', 'icon' => 'lucide:file-text', 'hint' => null],
            ['id' => 'team', 'label' => 'Team', 'icon' => 'lucide:users', 'hint' => $site->team?->name ?? 'Personal'],
        ],
        'Domains and email' => [
            [
                'id' => 'domains',
                'label' => 'Domains',
                'icon' => 'lucide:globe',
                'hint' => $domainsNeedingDns->isNotEmpty()
                    ? $domainsNeedingDns->count() . ' need DNS'
                    : ($siteDomains->isEmpty()
                        ? 'None'
                        : $siteDomains->count()),
                'attention' => $domainsNeedingDns->isNotEmpty(),
            ],
            ['id' => 'cdn', 'label' => 'CDN', 'icon' => 'lucide:cloud', 'hint' => $site->hasBunnyCdn() ? 'Bunny' : 'Off'],
            ['id' => 'email', 'label' => 'Outgoing email', 'icon' => 'lucide:mail', 'hint' => $emailSummary],
        ],
        'Build and runtime' => [
            ['id' => 'runtime', 'label' => 'Runtime', 'icon' => 'lucide:cpu', 'hint' => 'PHP ' . $site->php_version],
            [
                'id' => 'variables',
                'label' => 'Variables',
                'icon' => 'lucide:key-round',
                'hint' => count($projectVars['lockedLines']) === 0 ? 'None' : count($projectVars['lockedLines']),
            ],
            [
                'id' => 'build-commands',
                'label' => 'Site-wide build steps',
                'icon' => 'lucide:hammer',
                'hint' => $buildStepCounts->sum() === 0 ? 'None' : $buildStepCounts->sum(),
            ],
            [
                'id' => 'add-ons',
                'label' => 'Add-ons',
                'icon' => 'lucide:puzzle',
                'hint' =>
                    collect(['Redis' => $site->redis_enabled, 'Meilisearch' => $site->meilisearch_enabled, 'RabbitMQ' => $site->rabbitmq_enabled])
                        ->filter()
                        ->keys()
                        ->implode(', ') ?:
                    'None',
            ],
            ['id' => 'previews', 'label' => 'Previews', 'icon' => 'lucide:timer', 'hint' => $site->previewAutoStopLabel()],
        ],
        'Monitoring' => [
            [
                'id' => 'logs',
                'label' => 'Log shipping',
                'icon' => 'lucide:scroll-text',
                'hint' => $site->integrations->contains(fn($integration) => $integration->provider === \App\Enums\IntegrationProvider::Logzio)
                    ? 'Logz.io'
                    : 'Off',
            ],
            [
                'id' => 'performance',
                'label' => 'Performance',
                'icon' => 'lucide:gauge',
                'hint' =>
                    \App\Enums\IntegrationProvider::NewRelic->isAvailable() &&
                    $site->integrations->contains(fn($integration) => $integration->provider === \App\Enums\IntegrationProvider::NewRelic)
                        ? 'New Relic'
                        : (config('lifna.performance.enabled')
                            ? 'Built in'
                            : 'Off'),
            ],
        ],
        'Security and access' => [
            [
                'id' => 'security-updates',
                'label' => 'Security updates',
                'icon' => 'lucide:shield-check',
                'hint' => $site->pilot_security_updates_enabled ? 'On' : 'Off',
            ],
            ['id' => 'access', 'label' => 'Access', 'icon' => 'lucide:lock', 'hint' => $accessRestricted ? 'Restricted' : 'Public'],
        ],
    ];
@endphp

<x-app-layout :title="$site->name . ' settings'" :currentSite="$site">
    <x-page-header :title="$site->name . ' settings'" icon="lucide:settings" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Settings'],
    ]">
        <x-slot:meta>
            <span>Site-wide settings apply to every environment.</span>
        </x-slot:meta>
        <x-slot:actions>
            <x-button variant="secondary" icon="lucide:arrow-left" :href="route('sites.show', $site->slug)">Back to site</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 lg:grid-cols-[220px,minmax(0,1fr)] gap-6">
        <nav aria-label="Settings sections" data-settings-nav class="min-w-0">
            <div class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1 lg:hidden">
                @foreach ($sectionGroups as $sections)
                    @foreach ($sections as $section)
                        <a href="#{{ $section['id'] }}" data-settings-nav-link="{{ $section['id'] }}"
                            class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:text-slate-900">
                            <iconify-icon icon="{{ $section['icon'] }}" class="text-sm"></iconify-icon>
                            {{ $section['label'] }}
                            @if (!empty($section['attention']))
                                <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                            @endif
                        </a>
                    @endforeach
                @endforeach
            </div>

            <div class="sticky top-4 hidden space-y-5 lg:block">
                @foreach ($sectionGroups as $group => $sections)
                    <div>
                        <p class="px-3 text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ $group }}</p>
                        <ul class="mt-1.5 space-y-0.5">
                            @foreach ($sections as $section)
                                <li>
                                    <a href="#{{ $section['id'] }}" data-settings-nav-link="{{ $section['id'] }}"
                                        class="flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm text-slate-600 hover:bg-white hover:text-slate-900">
                                        <iconify-icon icon="{{ $section['icon'] }}" class="text-base text-slate-400"></iconify-icon>
                                        <span class="min-w-0 flex-1 truncate">{{ $section['label'] }}</span>
                                        @if ($section['hint'] !== null)
                                            <span
                                                class="shrink-0 text-xs {{ !empty($section['attention']) ? 'font-medium text-amber-700' : 'text-slate-400' }}">{{ $section['hint'] }}</span>
                                        @endif
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </nav>

        <div class="space-y-8 min-w-0">
            <section class="space-y-4" aria-labelledby="settings-group-general">
                <h2 id="settings-group-general" class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">General</h2>

                <x-card id="site-details" class="scroll-mt-6" title="Site details"
                    subtitle="Change the display name shown in Lifna. The site URL stays the same.">
                    <form method="POST" action="{{ route('sites.name.update', $site->slug) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                        @csrf
                        @method('PATCH')
                        <label class="block flex-1">
                            <span class="block text-xs font-medium text-slate-600 mb-1">Site name</span>
                            <input type="text" name="site_name" value="{{ old('site_name', $site->name) }}" required maxlength="80"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            @error('site_name')
                                <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                            @enderror
                        </label>
                        <x-button variant="primary" size="sm" icon="lucide:save" class="sm:mb-0.5">Save site name</x-button>
                    </form>
                </x-card>

                @php
                    $teamChoices = auth()->user()->teams()->orderBy('name')->get()->filter(fn($t) => $t->membership->role->canChangeSites());
                @endphp
                <x-card id="team" class="scroll-mt-6" title="Team"
                    subtitle="Everyone in the team can see this site. Developers and above can deploy and change it.">
                    @can('delete', $site)
                        <form method="POST" action="{{ route('sites.team.update', $site->slug) }}" data-site-team-form
                            class="flex flex-col gap-3 sm:flex-row sm:items-end">
                            @csrf
                            @method('PATCH')
                            <label class="block flex-1">
                                <span class="block text-xs font-medium text-slate-600 mb-1">Owned by</span>
                                <select name="team_id"
                                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                    <option value="" @selected(!$site->team_id)>{{ $site->user?->name ?? 'Creator' }} (personal)</option>
                                    @foreach ($teamChoices as $choice)
                                        <option value="{{ $choice->id }}" @selected($site->team_id === $choice->id)>{{ $choice->name }}</option>
                                    @endforeach
                                    @if ($site->team && !$teamChoices->contains('id', $site->team_id))
                                        <option value="{{ $site->team_id }}" selected>{{ $site->team->name }}</option>
                                    @endif
                                </select>
                            </label>
                            <x-button variant="primary" size="sm" icon="lucide:arrow-right-left" class="sm:mb-0.5">Move site</x-button>
                        </form>
                        @if ($teamChoices->isEmpty())
                            <p class="mt-3 text-xs text-slate-500">You're not in a team yet. <a href="{{ route('teams.create') }}"
                                    class="font-medium text-purple-700 hover:text-purple-900">Create a team</a> to share this site.</p>
                        @endif
                    @else
                        <p class="text-sm text-slate-700">{{ $site->team?->name ?? 'Personal' }}</p>
                    @endcan
                </x-card>
            </section>

            <section class="space-y-4" aria-labelledby="settings-group-domains">
                <h2 id="settings-group-domains" class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Domains and email</h2>

                <x-card id="domains" class="scroll-mt-6" title="Domains" subtitle="Production hostnames, DNS verification, and the default public URL.">
                    @if ($domainsNeedingDns->isNotEmpty())
                        <x-slot:actions>
                            <x-badge tone="warning">{{ $domainsNeedingDnsLabel }}</x-badge>
                        </x-slot:actions>
                    @elseif ($siteDomains->isNotEmpty())
                        <x-slot:actions>
                            <x-badge tone="success" icon="lucide:check">All verified</x-badge>
                        </x-slot:actions>
                    @endif
                    <div class="space-y-4">
                        @if ($site->isFree())
                            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                                Activate Live before adding production domains.
                            </div>
                        @else
                            @if ($siteDomains->isNotEmpty())
                                <div class="overflow-hidden rounded-xl border border-slate-200">
                                    <div class="divide-y divide-slate-200">
                                        @foreach ($siteDomains as $domain)
                                            @php
                                                $dnsTone =
                                                    ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][
                                                        $domain->domain_status
                                                    ] ?? 'neutral';
                                                $sslTone =
                                                    ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][
                                                        $domain->ssl_status
                                                    ] ?? 'neutral';
                                            @endphp
                                            <div class="bg-white p-4">
                                                <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                                    <div class="min-w-0 space-y-2">
                                                        <div class="flex flex-wrap items-center gap-1.5">
                                                            <code
                                                                class="max-w-full truncate rounded bg-slate-100 px-2 py-1 text-xs text-slate-700">{{ $domain->domain }}</code>
                                                            @if ($domain->is_primary)
                                                                <x-badge tone="info">Default</x-badge>
                                                            @endif
                                                            <x-badge :tone="$dnsTone">DNS {{ ucfirst($domain->domain_status) }}</x-badge>
                                                            <x-badge :tone="$sslTone">SSL {{ ucfirst($domain->ssl_status) }}</x-badge>
                                                        </div>
                                                        @if ($domain->check_error)
                                                            <p class="text-xs text-red-600">{{ $domain->check_error }}</p>
                                                        @endif
                                                        @if ($domain->last_checked_at)
                                                            <p class="text-xs text-slate-400">Last checked {{ $domain->last_checked_at->diffForHumans() }}</p>
                                                        @endif
                                                    </div>

                                                    <div class="flex shrink-0 flex-wrap gap-2">
                                                        @if ($domain->id)
                                                            <form method="POST" action="{{ route('sites.domains.verify', [$site->slug, $domain->id]) }}">
                                                                @csrf
                                                                <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                                            </form>
                                                            @if ($domain->verified && !$domain->is_primary)
                                                                <form method="POST" action="{{ route('sites.domains.primary', [$site->slug, $domain->id]) }}">
                                                                    @csrf
                                                                    <x-button variant="secondary" size="sm" icon="lucide:star">Set default</x-button>
                                                                </form>
                                                            @endif
                                                            <form method="POST" action="{{ route('sites.domains.remove', [$site->slug, $domain->id]) }}"
                                                                onsubmit="return confirm('Remove this domain?')">
                                                                @csrf
                                                                @method('DELETE')
                                                                <x-button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-button>
                                                            </form>
                                                        @else
                                                            <form method="POST" action="{{ route('sites.domain.verify', $site->slug) }}">
                                                                @csrf
                                                                <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                                            </form>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            <details class="group rounded-xl border border-slate-200 bg-slate-50 text-sm text-slate-700"
                                @if ($domainsNeedingDns->isNotEmpty() || $siteDomains->isEmpty()) open @endif>
                                <summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-3">
                                    <iconify-icon icon="lucide:chevron-right"
                                        class="text-base text-slate-400 transition-transform group-open:rotate-90"></iconify-icon>
                                    <span class="font-semibold text-slate-900">Point your DNS here</span>
                                    @if ($siteDomains->isNotEmpty() && $domainsNeedingDns->isEmpty())
                                        <span class="text-xs text-slate-500">All domains already point to Lifna.</span>
                                    @endif
                                </summary>
                                <div class="grid gap-4 border-t border-slate-200 p-4 lg:grid-cols-[minmax(0,1fr),minmax(280px,0.9fr)] lg:items-start">
                                    <p class="text-xs leading-5 text-slate-500">
                                        Add this record at your DNS provider. For a subdomain, create a CNAME. For a root domain, use ALIAS, ANAME, or CNAME
                                        flattening.
                                    </p>
                                    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                                        <div class="grid grid-cols-[88px,minmax(0,1fr)] border-b border-slate-100 text-xs">
                                            <span class="bg-slate-50 px-3 py-2 font-semibold text-slate-500">Host</span>
                                            @if ($domainsNeedingDns->isNotEmpty())
                                                <code
                                                    class="break-all px-3 py-2 font-mono text-slate-800">{{ $domainsNeedingDns->pluck('domain')->implode(', ') }}</code>
                                            @elseif ($siteDomains->isNotEmpty())
                                                <code
                                                    class="break-all px-3 py-2 font-mono text-slate-800">{{ $siteDomains->pluck('domain')->implode(', ') }}</code>
                                            @else
                                                <span class="px-3 py-2 text-slate-500">The domain you add below</span>
                                            @endif
                                        </div>
                                        <div class="grid grid-cols-[88px,minmax(0,1fr)] border-b border-slate-100 text-xs">
                                            <span class="bg-slate-50 px-3 py-2 font-semibold text-slate-500">Type</span>
                                            <code class="px-3 py-2 font-mono text-slate-800">CNAME</code>
                                        </div>
                                        <div class="grid grid-cols-[88px,minmax(0,1fr)] text-xs">
                                            <span class="bg-slate-50 px-3 py-2 font-semibold text-slate-500">Value</span>
                                            <code class="break-all px-3 py-2 font-mono text-slate-800">{{ $customDomainTarget }}</code>
                                        </div>
                                    </div>
                                </div>
                            </details>

                            <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="grid gap-3 sm:grid-cols-[minmax(0,1fr),auto]">
                                @csrf
                                <label class="block">
                                    <span class="sr-only">Domain</span>
                                    <input type="text" name="custom_domain" placeholder="Add a domain, e.g. www.example.com" required
                                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                </label>
                                <x-button variant="primary" size="sm" icon="lucide:plus">Add domain</x-button>
                            </form>
                        @endif
                    </div>
                </x-card>

                <x-card id="cdn" class="scroll-mt-6" title="Bunny CDN" subtitle="Per-site pull zone and cache purge.">
                    <x-slot:actions>
                        <x-badge :tone="$site->hasBunnyCdn() ? 'success' : 'neutral'">{{ $site->hasBunnyCdn() ? 'Enabled' : 'Off' }}</x-badge>
                    </x-slot:actions>
                    <div class="space-y-4">
                        @if ($site->hasBunnyCdn())
                            <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm">
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <div>
                                        <p class="text-xs font-medium text-slate-500">Bunny hostname</p>
                                        <code
                                            class="mt-1 block break-all rounded bg-white px-2 py-1 text-xs text-slate-800">{{ $site->bunny_cdn_hostname }}</code>
                                    </div>
                                    <div>
                                        <p class="text-xs font-medium text-slate-500">Origin</p>
                                        <code class="mt-1 block break-all rounded bg-white px-2 py-1 text-xs text-slate-800">{{ $bunnyOrigin }}</code>
                                    </div>
                                </div>
                                <p class="mt-3 text-xs text-slate-500">Your domains reach the CDN through the CNAME shown under
                                    <a href="#domains" class="font-medium text-purple-700 hover:text-purple-900">Domains</a>.
                                </p>
                                @if ($site->bunny_last_synced_at)
                                    <p class="mt-1 text-xs text-slate-500">Last synced {{ $site->bunny_last_synced_at->diffForHumans() }}</p>
                                @endif
                            </div>

                            @if ($site->bunny_last_error)
                                <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                                    {{ $site->bunny_last_error }}
                                </div>
                            @endif

                            <form method="POST" action="{{ route('sites.cdn.purge', $site->slug) }}">
                                @csrf
                                <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Purge Bunny cache</x-button>
                            </form>
                        @else
                            @if ($bunnyConfigured)
                                <form method="POST" action="{{ route('sites.cdn.enable', $site->slug) }}">
                                    @csrf
                                    <x-button variant="primary" size="sm" icon="lucide:cloud">Enable Bunny CDN</x-button>
                                </form>
                            @else
                                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
                                    Bunny CDN is not configured on this Lifna install.
                                </div>
                            @endif
                        @endif
                    </div>
                </x-card>
                <x-card id="email" class="scroll-mt-6" title="Outgoing email"
                    subtitle="Password resets, contact forms and any other email your Drupal site sends.">
                    <x-slot:actions>
                        <x-badge :tone="$site->email_sending_enabled ? 'success' : 'neutral'">{{ $emailSummary }}</x-badge>
                    </x-slot:actions>
                    @php
                        $emailMode = old('mode', $site->email_use_platform_relay ? 'platform' : 'custom');
                        $sendingDomains = $site->sendingDomains;
                        $selectedSendingDomainId = (int) old('sending_domain_id', $site->sending_domain_id ?? $sendingDomains->first()?->id);
                        $selectedSendingDomain = $sendingDomains->firstWhere('id', $selectedSendingDomainId);
                        $relayFromLocal = old(
                            'relay_from_local',
                            $site->relay_from_address &&
                            $selectedSendingDomain &&
                            str_ends_with($site->relay_from_address, '@' . $selectedSendingDomain->domain)
                                ? strstr($site->relay_from_address, '@', true)
                                : 'hello',
                        );
                        $suggestedSendingDomain =
                            'notifications.' . ($site->custom_domain ? preg_replace('/^www\./', '', $site->custom_domain) : 'example.com');
                        $sendingAs = $site->relayFromName() . ' <' . $site->relayFromAddress() . '>';
                        $emailStatus = match (true) {
                            !$site->email_sending_enabled => [
                                'box' => 'border-slate-200 bg-slate-50 text-slate-700',
                                'icon' => 'lucide:mail-x',
                                'title' => 'Email is off',
                                'detail' => "Drupal's emails are kept back and never delivered.",
                            ],
                            !$site->email_use_platform_relay => [
                                'box' => 'border-emerald-200 bg-emerald-50 text-emerald-900',
                                'icon' => 'lucide:mail-check',
                                'title' => 'Sending through your own SMTP server',
                                'detail' => $site->smtp_host ?: null,
                            ],
                            $site->relaySenderReady() => [
                                'box' => 'border-emerald-200 bg-emerald-50 text-emerald-900',
                                'icon' => 'lucide:mail-check',
                                'title' => 'Sending as ' . $sendingAs,
                                'detail' => null,
                            ],
                            $selectedSendingDomain !== null && !$selectedSendingDomain->isVerified() => [
                                'box' => 'border-sky-200 bg-sky-50 text-sky-900',
                                'icon' => 'lucide:mail',
                                'title' => 'Sending as ' . $sendingAs,
                                'detail' => "Drupal keeps sending from {$site->relayFromAddress()} until {$selectedSendingDomain->domain} is verified.",
                            ],
                            default => [
                                'box' => 'border-sky-200 bg-sky-50 text-sky-900',
                                'icon' => 'lucide:mail',
                                'title' => 'Sending as ' . $sendingAs,
                                'detail' => 'Add your own domain below if you want email to come from it.',
                            ],
                        };
                    @endphp
                    <form id="email-settings" method="POST" action="{{ route('sites.email.save', $site->slug) }}" class="space-y-5">
                        @csrf
                        <div data-email-status class="flex items-start gap-3 rounded-lg border px-4 py-3 text-sm {{ $emailStatus['box'] }}">
                            <iconify-icon icon="{{ $emailStatus['icon'] }}" class="mt-0.5 text-lg"></iconify-icon>
                            <span class="min-w-0">
                                <span class="block font-medium break-words">{{ $emailStatus['title'] }}</span>
                                @if ($emailStatus['detail'])
                                    <span class="mt-0.5 block text-xs opacity-80">{{ $emailStatus['detail'] }}</span>
                                @endif
                            </span>
                        </div>

                        <input type="hidden" name="email_sending_enabled" value="0">
                        <label class="flex items-center gap-3 text-sm cursor-pointer">
                            <input type="checkbox" name="email_sending_enabled" value="1" @checked(old('email_sending_enabled', $site->email_sending_enabled))
                                class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span class="font-medium text-slate-900">Allow this site to send email</span>
                        </label>

                        <fieldset class="space-y-2">
                            <legend class="mb-2 text-xs font-medium text-slate-600">Send with</legend>
                            <div class="grid sm:grid-cols-2 gap-3">
                                <label
                                    class="flex items-start gap-3 rounded-lg border border-slate-200 px-4 py-3 cursor-pointer has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50/40">
                                    <input type="radio" name="mode" value="platform" @checked($emailMode === 'platform')
                                        class="mt-1 text-purple-700 focus:ring-purple-700">
                                    <span>
                                        <span class="block font-medium text-slate-900">Lifna <span
                                                class="text-xs font-normal text-slate-500">(recommended)</span></span>
                                        <span class="block text-xs text-slate-500 mt-0.5">Nothing to set up.
                                            {{ number_format(config('lifna.platform_smtp.monthly_quota')) }} emails a month included.</span>
                                    </span>
                                </label>
                                <label
                                    class="flex items-start gap-3 rounded-lg border border-slate-200 px-4 py-3 cursor-pointer has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50/40">
                                    <input type="radio" name="mode" value="custom" @checked($emailMode === 'custom')
                                        class="mt-1 text-purple-700 focus:ring-purple-700">
                                    <span>
                                        <span class="block font-medium text-slate-900">My own SMTP server</span>
                                        <span class="block text-xs text-slate-500 mt-0.5">For when you already use a mail provider.</span>
                                    </span>
                                </label>
                            </div>
                        </fieldset>

                        <div data-email-platform-details class="space-y-5 {{ $emailMode === 'platform' ? '' : 'hidden' }}">
                            <section class="rounded-lg border border-slate-200" aria-labelledby="sending-domains-heading">
                                <div class="flex flex-col gap-1 border-b border-slate-200 px-4 py-3">
                                    <h3 id="sending-domains-heading" class="text-sm font-semibold text-slate-900">Sending domain <span
                                            class="font-normal text-slate-500">(optional)</span></h3>
                                    <p class="text-xs text-slate-500">Send from your own domain instead of Lifna's. We suggest
                                        <code class="font-mono">{{ $suggestedSendingDomain }}</code>, so it never clashes with your team's own email.
                                    </p>
                                </div>

                                @foreach ($sendingDomains as $sendingDomain)
                                    @php
                                        $records = $sendingDomain->records();
                                        $failing = $sendingDomain->failingRecords();
                                        $alternative = $sendingDomain->registeredElsewhere() ? $sendingDomain->suggestedAlternative() : null;
                                    @endphp
                                    <div class="border-b border-slate-200 px-4 py-4 space-y-3" data-sending-domain="{{ $sendingDomain->domain }}">
                                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                            <label class="flex min-w-0 items-start gap-3 {{ $sendingDomains->count() > 1 ? 'cursor-pointer' : '' }}">
                                                @if ($sendingDomains->count() > 1)
                                                    <input type="radio" name="sending_domain_id" value="{{ $sendingDomain->id }}"
                                                        @checked($selectedSendingDomainId === $sendingDomain->id) class="mt-1 text-purple-700 focus:ring-purple-700"
                                                        aria-label="Send from {{ $sendingDomain->domain }}">
                                                @else
                                                    <input type="hidden" name="sending_domain_id" value="{{ $sendingDomain->id }}">
                                                    <iconify-icon icon="lucide:globe" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                                                @endif
                                                <span class="min-w-0 space-y-1">
                                                    <span class="flex flex-wrap items-center gap-2">
                                                        <code
                                                            class="truncate font-mono text-sm font-medium text-slate-900">{{ $sendingDomain->domain }}</code>
                                                        <x-badge :tone="$sendingDomain->registeredElsewhere() ? 'warning' : $sendingDomain->statusTone()"
                                                            :pulse="$sendingDomain->isVerifying()">{{ $sendingDomain->registeredElsewhere() ? 'In use elsewhere' : $sendingDomain->statusLabel() }}</x-badge>
                                                    </span>
                                                    @if ($sendingDomain->last_checked_at && !$sendingDomain->registeredElsewhere())
                                                        <span class="block text-xs text-slate-500">
                                                            Checked {{ $sendingDomain->last_checked_at->diffForHumans() }}
                                                            @unless ($sendingDomain->isVerified())
                                                                · Lifna re-checks every 10 minutes
                                                            @endunless
                                                        </span>
                                                    @endif
                                                </span>
                                            </label>
                                            <div class="flex shrink-0 flex-wrap gap-2">
                                                @unless ($sendingDomain->isVerified() || $sendingDomain->registeredElsewhere())
                                                    <x-button variant="secondary" size="sm" icon="lucide:badge-check"
                                                        form="sending-domain-verify-{{ $sendingDomain->id }}">Verify records</x-button>
                                                @endunless
                                                <x-button type="button" variant="ghost" size="sm" icon="lucide:trash-2"
                                                    onclick="openConfirmModal('confirm-remove-sending-domain-{{ $sendingDomain->id }}')">Remove</x-button>
                                            </div>
                                        </div>

                                        @if ($sendingDomain->registeredElsewhere())
                                            <div data-sending-domain-in-use
                                                class="flex flex-col gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-3 text-xs text-amber-900 sm:flex-row sm:items-center sm:justify-between">
                                                <span>{{ $sendingDomain->domain }} is already set up to send email from another account, often an older
                                                    hosting platform.
                                                    @if ($alternative)
                                                        The quickest fix is to send from <code class="font-mono">{{ $alternative }}</code> instead.
                                                    @else
                                                        Remove it there first, or pick a different domain.
                                                    @endif
                                                </span>
                                                @if ($alternative)
                                                    <x-button variant="primary" size="sm" icon="lucide:wand-sparkles" class="shrink-0"
                                                        form="sending-domain-replace-{{ $sendingDomain->id }}">Use {{ $alternative }}</x-button>
                                                @endif
                                            </div>
                                        @elseif ($sendingDomain->check_error)
                                            <p class="flex items-start gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                                                <iconify-icon icon="lucide:x-circle"
                                                    class="mt-0.5"></iconify-icon><span>{{ $sendingDomain->check_error }}</span>
                                            </p>
                                        @elseif ($sendingDomain->hasFailed() && $failing !== [])
                                            <p class="flex items-start gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                                                <iconify-icon icon="lucide:x-circle"
                                                    class="mt-0.5"></iconify-icon><span>{{ count($failing) === 1 ? '1 record' : count($failing) . ' records' }}
                                                    didn't pass. Fix
                                                    {{ count($failing) === 1 ? 'it' : 'them' }} at your DNS provider, then verify again.</span>
                                            </p>
                                        @elseif (!$sendingDomain->isVerified() && $records !== [])
                                            <p class="text-xs text-slate-600">Copy these records into your DNS provider, then click
                                                <span class="font-medium">Verify records</span>. DNS changes can take a while to show up.
                                            </p>
                                        @endif

                                        @if ($records !== [] && !$sendingDomain->registeredElsewhere())
                                            <details class="group overflow-hidden rounded-lg border border-slate-200"
                                                @unless ($sendingDomain->isVerified()) open @endunless>
                                                <summary
                                                    class="flex cursor-pointer list-none items-center gap-2 bg-slate-50 px-3 py-2 text-xs font-medium text-slate-600">
                                                    <iconify-icon icon="lucide:chevron-right"
                                                        class="text-sm text-slate-400 transition-transform group-open:rotate-90"></iconify-icon>
                                                    {{ $sendingDomain->isVerified() ? 'All ' . count($records) . ' DNS records verified' : count($records) . ' DNS records' }}
                                                </summary>
                                                <div class="overflow-x-auto border-t border-slate-200">
                                                    <table class="w-full min-w-[640px] text-left text-xs">
                                                        <thead class="bg-slate-50 text-slate-500">
                                                            <tr>
                                                                <th class="px-3 py-2 font-medium w-16">Type</th>
                                                                <th class="px-3 py-2 font-medium">Name</th>
                                                                <th class="px-3 py-2 font-medium">Value</th>
                                                                <th class="px-3 py-2 font-medium w-14">Priority</th>
                                                                <th class="px-3 py-2 font-medium w-24">Status</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="divide-y divide-slate-200 bg-white text-slate-700">
                                                            @foreach ($records as $record)
                                                                <tr class="align-top">
                                                                    <td class="px-3 py-2"><code class="font-mono">{{ $record['type'] ?? 'TXT' }}</code></td>
                                                                    <td class="px-3 py-2">
                                                                        <span class="flex items-start gap-1.5">
                                                                            <code class="whitespace-nowrap font-mono">{{ $record['name'] ?? '@' }}</code>
                                                                            <button type="button" data-copy-value="{{ $record['name'] ?? '@' }}"
                                                                                class="shrink-0 text-slate-400 hover:text-slate-700" aria-label="Copy name">
                                                                                <iconify-icon icon="lucide:copy"></iconify-icon>
                                                                            </button>
                                                                        </span>
                                                                    </td>
                                                                    <td class="px-3 py-2">
                                                                        <span class="flex items-start gap-1.5">
                                                                            <code class="break-all font-mono"
                                                                                title="{{ $record['value'] ?? '' }}">{{ $record['value'] ?? '' }}</code>
                                                                            <button type="button" data-copy-value="{{ $record['value'] ?? '' }}"
                                                                                class="shrink-0 text-slate-400 hover:text-slate-700" aria-label="Copy value">
                                                                                <iconify-icon icon="lucide:copy"></iconify-icon>
                                                                            </button>
                                                                        </span>
                                                                    </td>
                                                                    <td class="px-3 py-2 font-mono text-slate-500">{{ $record['priority'] ?? '' }}</td>
                                                                    <td class="px-3 py-2">
                                                                        <x-badge
                                                                            :tone="\App\Models\SiteSendingDomain::toneFor($record['status'] ?? null)">{{ \App\Models\SiteSendingDomain::labelFor($record['status'] ?? null) }}</x-badge>
                                                                    </td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                                <p
                                                    class="break-words border-t border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-500 [overflow-wrap:anywhere]">
                                                    Recommended: a DMARC record too, <code class="font-mono">TXT _dmarc.{{ $sendingDomain->domain }}</code>
                                                    with <code class="font-mono">v=DMARC1; p=none;</code>
                                                </p>
                                            </details>
                                        @endif
                                    </div>
                                @endforeach

                                <details class="group px-4 py-4" @if ($sendingDomains->isEmpty() || $errors->sendingDomain->any()) open @endif>
                                    <summary
                                        class="{{ $sendingDomains->isEmpty() ? 'hidden' : 'flex' }} cursor-pointer list-none items-center gap-1.5 text-xs font-medium text-purple-700 hover:text-purple-900">
                                        <iconify-icon icon="lucide:plus"></iconify-icon> Add another domain
                                    </summary>
                                    <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start {{ $sendingDomains->isEmpty() ? '' : 'mt-3' }}">
                                        <label class="block">
                                            <span class="sr-only">Domain</span>
                                            <input type="text" name="domain" form="sending-domain-add" value="{{ old('domain') }}"
                                                placeholder="{{ $sendingDomains->isEmpty() ? $suggestedSendingDomain : 'notifications.example.com' }}"
                                                autocomplete="off" spellcheck="false" class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                                            <x-field-error :messages="$errors->sendingDomain->get('domain')" class="text-xs" />
                                        </label>
                                        <x-button :variant="$sendingDomains->isEmpty() ? 'primary' : 'secondary'" size="sm" icon="lucide:plus" form="sending-domain-add" class="sm:mt-0.5">Add
                                            domain</x-button>
                                    </div>
                                    <label class="mt-2 flex items-center gap-2 text-xs text-slate-500">
                                        Sent from
                                        <select name="region" form="sending-domain-add"
                                            class="rounded-md border-slate-200 py-0.5 pl-2 pr-7 text-xs text-slate-600 shadow-none">
                                            @foreach (\App\Models\SiteSendingDomain::REGIONS as $value => $label)
                                                <option value="{{ $value }}" @selected(old('region', config('lifna.resend.region')) === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                </details>
                            </section>

                            <section class="rounded-lg border border-slate-200 p-4 space-y-4" aria-labelledby="sender-heading">
                                <h3 id="sender-heading" class="text-sm font-semibold text-slate-900">Sender</h3>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <label class="block min-w-0">
                                        <span class="block text-xs font-medium text-slate-600 mb-1">From address</span>
                                        @if ($selectedSendingDomain)
                                            <span
                                                class="flex rounded-lg border border-slate-300 shadow-sm focus-within:border-purple-500 focus-within:ring-1 focus-within:ring-purple-500">
                                                <input type="text" name="relay_from_local" value="{{ $relayFromLocal }}" autocomplete="off"
                                                    class="min-w-0 flex-1 rounded-l-lg border-0 text-sm focus:ring-0">
                                                <span data-sender-suffix
                                                    class="flex min-w-0 max-w-[65%] items-center truncate rounded-r-lg border-l border-slate-200 bg-slate-50 px-3 text-sm text-slate-500">{{ '@' . $selectedSendingDomain->domain }}</span>
                                            </span>
                                            <x-field-error :messages="$errors->get('relay_from_local')" class="text-xs" />
                                        @else
                                            <input type="text" value="{{ $site->relayFromAddress() }}" disabled
                                                class="w-full rounded-lg border-slate-200 bg-slate-50 text-sm text-slate-500 shadow-sm">
                                            <span class="block text-xs text-slate-500 mt-1">Add a sending domain to send as your own address.</span>
                                        @endif
                                    </label>
                                    <label class="block min-w-0">
                                        <span class="block text-xs font-medium text-slate-600 mb-1">From name</span>
                                        <input type="text" name="relay_from_name" value="{{ old('relay_from_name', $site->relay_from_name) }}"
                                            placeholder="{{ $site->name }}" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                                    </label>
                                </div>

                                <details class="group text-xs">
                                    <summary class="flex cursor-pointer list-none items-center gap-1.5 text-slate-500 hover:text-slate-700">
                                        <iconify-icon icon="lucide:chevron-right" class="transition-transform group-open:rotate-90"></iconify-icon>
                                        Technical details
                                    </summary>
                                    <dl class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200">
                                        <div class="flex flex-col gap-1 px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between">
                                            <dt class="text-slate-500">Sending key</dt>
                                            <dd class="text-slate-700 sm:text-right">
                                                @if ($site->resend_api_key_id)
                                                    <code class="font-mono">lifna-{{ $site->slug }}</code>
                                                    <span class="text-slate-500">· can only send, and only as
                                                        {{ substr(strrchr($site->relayFromAddress(), '@'), 1) }}</span>
                                                @else
                                                    <span class="text-slate-500">Created for this site when you save</span>
                                                @endif
                                            </dd>
                                        </div>
                                        <div class="flex flex-col gap-1 px-3 py-2.5 sm:flex-row sm:items-start sm:justify-between">
                                            <dt class="text-slate-500">Environment variables</dt>
                                            <dd class="font-mono text-slate-600 sm:text-right">RESEND_API_KEY · MAIL_FROM_ADDRESS · MAIL_FROM_NAME</dd>
                                        </div>
                                    </dl>
                                </details>
                            </section>
                        </div>
                        <div data-email-custom-details class="rounded-lg border border-slate-200 p-4 space-y-4 {{ $emailMode === 'custom' ? '' : 'hidden' }}">
                            <h3 class="text-sm font-semibold text-slate-900">Custom SMTP details</h3>
                            <div class="grid sm:grid-cols-2 gap-3">
                                <label class="block">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">Host</span>
                                    <input type="text" name="smtp_host" value="{{ old('smtp_host', $site->smtp_host) }}" placeholder="smtp.example.com"
                                        class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">Port</span>
                                    <input type="number" name="smtp_port" value="{{ old('smtp_port', $site->smtp_port ?: 587) }}"
                                        class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">Username</span>
                                    <input type="text" name="smtp_username" value="{{ old('smtp_username', $site->smtp_username) }}" autocomplete="off"
                                        class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">Password</span>
                                    <input type="password" name="smtp_password"
                                        placeholder="{{ $site->smtp_password ? 'Leave blank to keep current password' : '' }}" autocomplete="new-password"
                                        class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">Encryption</span>
                                    <select name="smtp_encryption" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                                        @foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL/TLS', 'none' => 'None'] as $value => $label)
                                            <option value="{{ $value }}" @selected(old('smtp_encryption', $site->smtp_encryption ?: 'tls') === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">From address</span>
                                    <input type="email" name="smtp_from_address" value="{{ old('smtp_from_address', $site->smtp_from_address) }}"
                                        placeholder="noreply@example.com" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                                </label>
                                <label class="block sm:col-span-2">
                                    <span class="block text-xs font-medium text-slate-600 mb-1">From name</span>
                                    <input type="text" name="smtp_from_name" value="{{ old('smtp_from_name', $site->smtp_from_name) }}"
                                        placeholder="{{ $site->name }}" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                                </label>
                            </div>
                        </div>
                        <x-button variant="primary" size="sm">Save email settings</x-button>
                    </form>

                    <form id="sending-domain-add" method="POST" action="{{ route('sites.email.domains.store', $site->slug) }}" class="hidden">
                        @csrf
                    </form>
                    @foreach ($sendingDomains as $sendingDomain)
                        @if ($sendingDomain->registeredElsewhere() && $sendingDomain->suggestedAlternative())
                            <form id="sending-domain-replace-{{ $sendingDomain->id }}" method="POST"
                                action="{{ route('sites.email.domains.store', $site->slug) }}" class="hidden">
                                @csrf
                                <input type="hidden" name="domain" value="{{ $sendingDomain->suggestedAlternative() }}">
                                <input type="hidden" name="region" value="{{ $sendingDomain->region }}">
                                <input type="hidden" name="replaces" value="{{ $sendingDomain->id }}">
                            </form>
                        @endif
                        <form id="sending-domain-verify-{{ $sendingDomain->id }}" method="POST"
                            action="{{ route('sites.email.domains.verify', [$site->slug, $sendingDomain->id]) }}" class="hidden">
                            @csrf
                        </form>
                        <x-confirm-modal id="confirm-remove-sending-domain-{{ $sendingDomain->id }}" title="Remove {{ $sendingDomain->domain }}?"
                            message="It's also removed from Resend. If Drupal sends from it, it goes back to Lifna's default sender until you add another domain."
                            confirmLabel="Remove domain" method="DELETE" :action="route('sites.email.domains.destroy', [$site->slug, $sendingDomain->id])" />
                    @endforeach
                    <script>
                        document.addEventListener('DOMContentLoaded', () => {
                            const platformDetails = document.querySelector('[data-email-platform-details]');
                            const details = document.querySelector('[data-email-custom-details]');
                            const radios = document.querySelectorAll('input[name="mode"]');
                            const syncEmailMode = () => {
                                const selected = document.querySelector('input[name="mode"]:checked')?.value;
                                platformDetails?.classList.toggle('hidden', selected !== 'platform');
                                details?.classList.toggle('hidden', selected !== 'custom');
                            };

                            radios.forEach(radio => radio.addEventListener('change', syncEmailMode));
                            syncEmailMode();

                            document.querySelectorAll('input[name="sending_domain_id"][type="radio"]').forEach(radio => {
                                radio.addEventListener('change', () => {
                                    const suffix = document.querySelector('[data-sender-suffix]');
                                    const domain = radio.closest('[data-sending-domain]')?.dataset.sendingDomain;
                                    if (suffix && domain) suffix.textContent = '@' + domain;
                                });
                            });

                            document.querySelectorAll('[data-copy-value]').forEach(button => {
                                button.addEventListener('click', () => {
                                    navigator.clipboard?.writeText(button.dataset.copyValue).then(() => {
                                        const icon = button.querySelector('iconify-icon');
                                        icon?.setAttribute('icon', 'lucide:check');
                                        setTimeout(() => icon?.setAttribute('icon', 'lucide:copy'), 1500);
                                    });
                                });
                            });
                        });
                    </script>
                </x-card>
            </section>

            <section class="space-y-4" aria-labelledby="settings-group-runtime">
                <h2 id="settings-group-runtime" class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Build and runtime</h2>

                <x-card id="runtime" class="scroll-mt-6" title="Runtime and database"
                    subtitle="Site-wide stack used by every environment. Changing PHP restarts provisioned environments.">
                    <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200 text-sm">
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <dt class="text-slate-500">PHP</dt>
                            <dd><x-badge tone="purple">PHP {{ $site->php_version }}</x-badge></dd>
                        </div>
                        <div id="database" class="flex items-center justify-between gap-4 px-4 py-3">
                            <dt class="text-slate-500">Database</dt>
                            <dd class="text-right">
                                <x-badge tone="success">MariaDB</x-badge>
                                <span class="mt-1 block text-xs text-slate-500">Managed by Lifna, with isolated credentials per environment.</span>
                            </dd>
                        </div>
                    </dl>

                    <details class="mt-4 rounded-xl border border-slate-200 bg-slate-50">
                        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-slate-800">Change runtime</summary>
                        <form method="POST" action="{{ route('sites.runtime', $site->slug) }}" class="border-t border-slate-200 p-4 space-y-4">
                            @csrf
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">PHP version</span>
                                <select name="php_version"
                                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                    @foreach ($phpVersions as $version)
                                        <option value="{{ $version }}" @selected(old('php_version', $site->php_version) === $version)>PHP {{ $version }}@if (in_array($version, config('lifna.legacy_php_versions', []), true))
                                                (not offered for new sites)
                                            @endif
                                        </option>
                                    @endforeach
                                </select>
                                @if (in_array($site->php_version, config('lifna.legacy_php_versions', []), true))
                                    <span class="mt-1 block text-xs text-slate-500">PHP {{ $site->php_version }} keeps working on this site. Once you switch
                                        to a newer version you can't switch back.</span>
                                @endif
                            </label>
                            <label class="flex items-start gap-2 text-sm text-slate-700 cursor-pointer">
                                <input type="checkbox" name="confirm_runtime_change" value="1"
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span>Restart every provisioned environment on this site</span>
                            </label>
                            <x-button variant="primary" size="sm">Save site runtime</x-button>
                        </form>
                    </details>
                </x-card>

                <div id="variables" class="scroll-mt-6 space-y-3">
                    @include('env-vars.partials.editor', ['env' => null] + $projectVars)
                    @if ($projectVars['environments'] !== [])
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm shadow-sm"
                            data-env-var-overrides>
                            <span class="flex items-center gap-2 text-slate-600">
                                <iconify-icon icon="lucide:git-branch" class="text-base text-slate-400"></iconify-icon>
                                Override per environment:
                            </span>
                            @foreach ($projectVars['environments'] as $scope)
                                <a href="{{ $scope['url'] }}"
                                    class="inline-flex items-center gap-1.5 rounded-lg px-2 py-1 font-medium text-purple-700 hover:bg-purple-50 hover:text-purple-900">
                                    {{ $scope['label'] }}
                                    <span
                                        class="rounded-full bg-slate-100 px-1.5 py-0.5 text-[11px] leading-none text-slate-500">{{ $scope['count'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>

                <x-card id="build-commands" class="scroll-mt-6" title="Site-wide build steps"
                    subtitle="Build steps shared by every environment of a type, such as compiling theme assets. They run after each environment's own build commands.">
                    <div class="space-y-4">
                        @if ($site->productionEnvironment)
                            <a href="{{ route('environments.commands', [$site->slug, $site->productionEnvironment->slug]) }}"
                                class="flex items-center gap-2 rounded-lg border border-purple-200 bg-purple-50 px-3 py-2 text-sm text-purple-900 hover:bg-purple-100">
                                <iconify-icon icon="lucide:square-code" class="text-base text-purple-700"></iconify-icon>
                                <span>Composer, deploy and Drush commands are set per environment. <span class="font-semibold">Edit
                                        {{ $site->productionEnvironment->name }}'s
                                        build and deploy commands</span></span>
                            </a>
                        @endif
                        <form method="POST" action="{{ route('sites.build-steps.update', $site->slug) }}" data-command-form>
                            @csrf
                            @method('PUT')
                            <div data-command-tabs class="space-y-4">
                                <div role="tablist" aria-label="Environment type"
                                    class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-sm font-semibold">
                                    @foreach (\App\Models\Site::BUILD_STEP_TYPES as $type => $label)
                                        <button type="button" role="tab" id="build-steps-tab-{{ $type }}"
                                            aria-controls="build-steps-panel-{{ $type }}" data-command-tab="{{ $type }}"
                                            aria-selected="{{ $type === $buildStepTab ? 'true' : 'false' }}"
                                            class="inline-flex items-center gap-2 rounded-md px-3 py-1.5 text-slate-600 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-purple-500/30 aria-selected:bg-white aria-selected:text-purple-800 aria-selected:shadow-sm">
                                            {{ $label }}
                                            <span data-command-tab-count="{{ $type }}"
                                                class="{{ $buildStepCounts[$type] === 0 ? 'hidden' : '' }} rounded-full bg-purple-100 px-1.5 text-xs font-semibold text-purple-800">{{ $buildStepCounts[$type] }}</span>
                                        </button>
                                    @endforeach
                                </div>

                                @foreach (\App\Models\Site::BUILD_STEP_TYPES as $type => $label)
                                    <div role="tabpanel" id="build-steps-panel-{{ $type }}" aria-labelledby="build-steps-tab-{{ $type }}"
                                        data-command-panel="{{ $type }}" @class(['hidden' => $type !== $buildStepTab])>
                                        <span id="build_steps_{{ $type }}-label" class="sr-only">{{ $label }} build steps</span>
                                        @php
                                            $inheriting =
                                                $type !== 'production' && (bool) old("build_steps_inherit.{$type}", $site->inheritsProductionBuildSteps($type));
                                        @endphp
                                        @if ($type !== 'production')
                                            <input type="hidden" name="build_steps_inherit[{{ $type }}]" value="0">
                                            <label
                                                class="mb-4 flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                                                <input type="checkbox" name="build_steps_inherit[{{ $type }}]" value="1"
                                                    data-command-inherit="{{ $type }}" @checked($inheriting)
                                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                <span>
                                                    <span class="block font-medium text-slate-900">Use the Production build steps</span>
                                                    <span class="block text-slate-500">{{ $label }} environments run the same site-wide steps as
                                                        Production. Untick to give them their own.</span>
                                                </span>
                                            </label>
                                            <div data-command-inherited="{{ $type }}" @class([
                                                'flex items-center gap-2 rounded-xl border border-dashed border-slate-300 px-4 py-6 text-sm text-slate-600',
                                                'hidden' => !$inheriting,
                                            ])>
                                                <iconify-icon icon="lucide:link" class="text-base text-purple-700"></iconify-icon>
                                                <span>Following Production. Edit the steps on the
                                                    <button type="button" data-command-tab-link="production"
                                                        class="font-medium text-purple-700 hover:text-purple-800">Production tab</button>.</span>
                                            </div>
                                        @endif
                                        <div data-command-own="{{ $type }}" @class(['hidden' => $inheriting])>
                                            @include('environments.partials.command-editor', [
                                                'name' => 'build_steps_' . $type,
                                                'field' => "build_steps[{$type}]",
                                                'value' => old("build_steps.{$type}", $site->ownBuildStepsFor($type)),
                                                'default' => '',
                                                'readonly' => false,
                                            ])
                                            <x-field-error :messages="$errors->get('build_steps.' . $type)" class="mt-2" />
                                            <p id="build_steps_{{ $type }}-hint" class="mt-3 flex items-start gap-2 text-xs text-slate-500">
                                                <iconify-icon icon="lucide:hammer" class="mt-px text-sm text-slate-400"></iconify-icon>
                                                <span>Runs after the build commands of every {{ Str::lower($label) }} environment, one line at a time from the
                                                    project root. Lines starting with <code class="rounded bg-slate-100 px-1 font-mono">#</code> are comments.
                                                    Leave it empty to add nothing.</span>
                                            </p>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <div data-command-unsaved role="status" aria-live="polite"
                                class="fixed bottom-6 left-1/2 z-40 hidden -translate-x-1/2 items-center gap-4 rounded-xl bg-slate-900 py-2.5 pl-4 pr-2.5 text-sm text-white shadow-xl shadow-slate-900/30">
                                <span class="flex items-center gap-2">
                                    <iconify-icon icon="lucide:circle-alert" class="text-lg text-amber-400"></iconify-icon>
                                    <span data-command-unsaved-count>1 unsaved change</span>
                                </span>
                                <span class="flex items-center gap-2">
                                    <button type="button" data-command-reset
                                        class="rounded-lg border border-slate-700 px-3 py-1.5 text-sm font-semibold text-slate-100 transition-colors hover:bg-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-400">
                                        Reset
                                    </button>
                                    <x-button size="sm" class="!px-4 !text-sm">Save build steps</x-button>
                                </span>
                            </div>
                        </form>
                    </div>
                </x-card>
                <x-card id="add-ons" class="scroll-mt-6" title="Add-ons"
                    subtitle="Site-wide services are applied by restarting provisioned environments.">
                    <form method="POST" action="{{ route('sites.addons', $site->slug) }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="redis_enabled" value="0">
                        <label class="flex items-start gap-3 cursor-pointer rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                            <input type="checkbox" name="redis_enabled" value="1" @checked(old('redis_enabled', $site->redis_enabled))
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span class="min-w-0">
                                <span class="block font-medium text-slate-900">Redis cache <span class="ml-1 text-xs text-emerald-700">free</span></span>
                                <span class="block text-xs text-slate-500 mt-0.5">Page and entity cache for faster Drupal responses.</span>
                            </span>
                        </label>
                        @php
                            $meilisearchLocked = $site->isFree() && !$site->meilisearch_enabled;
                            $meilisearchPrice = '£' . number_format(config('lifna.meilisearch.price_pence') / 100, 2) . '/mo';
                        @endphp
                        <input type="hidden" name="meilisearch_enabled" value="0">
                        <label @class([
                            'flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm',
                            'cursor-pointer' => !$meilisearchLocked,
                            'cursor-not-allowed opacity-75' => $meilisearchLocked,
                        ]) data-addon="meilisearch">
                            <input type="checkbox" name="meilisearch_enabled" value="1" @checked(old('meilisearch_enabled', $site->meilisearch_enabled)) @disabled($meilisearchLocked)
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span class="min-w-0">
                                <span class="block font-medium text-slate-900">Meilisearch <span
                                        class="ml-1 text-xs text-purple-700">{{ $meilisearchPrice }}</span></span>
                                <span class="block text-xs text-slate-500 mt-0.5">Fast, typo-tolerant site search. Each environment gets its own private
                                    search engine ({{ config('lifna.meilisearch.memory') }} memory) with <code>MEILISEARCH_URL</code> and
                                    <code>MEILISEARCH_API_KEY</code> set. Use it with the
                                    <a href="{{ route('docs.setting-up-a-site') }}#use-meilisearch"
                                        class="font-medium text-purple-700 hover:text-purple-900">Meilisearch Drupal module</a>.
                                    Turning it off deletes the search indexes.</span>
                                @if ($meilisearchLocked)
                                    <span class="block text-xs text-amber-800 mt-1">Available on paid plans. Activate a plan to turn it on.</span>
                                @endif
                            </span>
                        </label>
                        @error('meilisearch_enabled')
                            <p class="text-xs text-red-600">{{ $message }}</p>
                        @enderror
                        @php
                            $rabbitmqLocked = $site->isFree() && !$site->rabbitmq_enabled;
                            $rabbitmqPrice = '£' . number_format(config('lifna.rabbitmq.price_pence') / 100, 2) . '/mo';
                        @endphp
                        <input type="hidden" name="rabbitmq_enabled" value="0">
                        <label @class([
                            'flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm',
                            'cursor-pointer' => !$rabbitmqLocked,
                            'cursor-not-allowed opacity-75' => $rabbitmqLocked,
                        ]) data-addon="rabbitmq">
                            <input type="checkbox" name="rabbitmq_enabled" value="1" @checked(old('rabbitmq_enabled', $site->rabbitmq_enabled)) @disabled($rabbitmqLocked)
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span class="min-w-0">
                                <span class="block font-medium text-slate-900">RabbitMQ <span
                                        class="ml-1 text-xs text-purple-700">{{ $rabbitmqPrice }}</span></span>
                                <span class="block text-xs text-slate-500 mt-0.5">A message broker for Drupal queues and background jobs. Each environment gets
                                    its
                                    own private broker ({{ config('lifna.rabbitmq.memory') }} memory) with <code>RABBITMQ_URL</code> and the
                                    <code>RABBITMQ_*</code> connection variables set. Use it with the
                                    <a href="{{ route('docs.setting-up-a-site') }}#use-rabbitmq"
                                        class="font-medium text-purple-700 hover:text-purple-900">Bunny Drupal module</a>.
                                    Turning it off deletes any queued messages.</span>
                                @if ($rabbitmqLocked)
                                    <span class="block text-xs text-amber-800 mt-1">Available on paid plans. Activate a plan to turn it on.</span>
                                @endif
                            </span>
                        </label>
                        @error('rabbitmq_enabled')
                            <p class="text-xs text-red-600">{{ $message }}</p>
                        @enderror
                        <x-button variant="primary" size="sm">Save add-ons</x-button>
                    </form>
                    <p class="mt-3 text-xs text-slate-500">Extra storage and higher plan limits are on the <a
                            href="{{ route('sites.usage', $site->slug) }}#plan" class="font-medium text-purple-700 hover:text-purple-900">Usage page</a>.
                    </p>
                </x-card>
                <x-card id="previews" class="scroll-mt-6" title="Previews"
                    subtitle="Branch previews stop on their own so they don't keep running when nobody is testing.">
                    <form method="POST" action="{{ route('sites.previews.save', $site->slug) }}" class="space-y-4">
                        @csrf
                        <label class="block text-sm">
                            <span class="block font-medium text-slate-900">Stop previews after</span>
                            <select name="preview_auto_stop_minutes"
                                class="mt-1 block w-full max-w-xs rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                @foreach (\App\Models\Site::PREVIEW_AUTO_STOP_OPTIONS as $minutes => $label)
                                    <option value="{{ $minutes }}" @selected((int) old('preview_auto_stop_minutes', $site->preview_auto_stop_minutes) === $minutes)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <span class="block text-xs leading-5 text-slate-500 mt-1">Counted from when a preview starts. A stopped preview keeps its data, and
                                you
                                can start it again from its environment page.</span>
                        </label>
                        @error('preview_auto_stop_minutes')
                            <p class="text-sm text-red-600">{{ $message }}</p>
                        @enderror
                        <input type="hidden" name="preview_automation" value="1">
                        <fieldset class="space-y-3" data-preview-automation>
                            <legend class="text-sm font-medium text-slate-900">Automation</legend>
                            <label class="flex items-start gap-3 text-sm">
                                <input type="checkbox" name="preview_auto_start" value="1" @checked($site->preview_auto_start)
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span><span class="block font-medium text-slate-900">Start a preview for each Lifna Pilot pull request</span>
                                    <span class="block text-xs leading-5 text-slate-500">Off: Pilot's pull requests wait until someone starts a
                                        preview.</span></span>
                            </label>
                            <label class="flex items-start gap-3 text-sm">
                                <input type="checkbox" name="preview_auto_deploy" value="1" @checked($site->preview_auto_deploy)
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span><span class="block font-medium text-slate-900">Deploy pushes to running previews straight away</span>
                                    <span class="block text-xs leading-5 text-slate-500">Off: new commits wait on the preview until someone deploys
                                        them.</span></span>
                            </label>
                            <label class="flex items-start gap-3 text-sm">
                                <input type="checkbox" name="preview_cleanup_on_close" value="1" @checked($site->preview_cleanup_on_close)
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span><span class="block font-medium text-slate-900">Remove previews when their pull request is merged or closed</span>
                                    <span class="block text-xs leading-5 text-slate-500">Only previews made for that pull request are removed when it closes
                                        without merging.</span></span>
                            </label>
                        </fieldset>
                        <x-button variant="primary" size="sm" icon="lucide:save">Save preview settings</x-button>
                    </form>
                </x-card>
            </section>

            <section class="space-y-4" aria-labelledby="settings-group-monitoring">
                <h2 id="settings-group-monitoring" class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Monitoring</h2>
                @include('sites._monitoring_cards')
            </section>

            <section class="space-y-4" aria-labelledby="settings-group-security">
                <h2 id="settings-group-security" class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Security and access</h2>

                <x-card id="security-updates" class="scroll-mt-6" title="Security updates"
                    subtitle="Automatically detect, prepare and test Drupal security updates.">
                    <x-slot:actions>
                        <x-badge :tone="$site->pilot_security_updates_enabled ? 'success' : 'neutral'">{{ $site->pilot_security_updates_enabled ? 'On' : 'Off' }}</x-badge>
                    </x-slot:actions>
                    <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="pilot_security_updates_enabled" value="0">
                        <label class="flex items-start gap-3 cursor-pointer rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                            <input type="checkbox" name="pilot_security_updates_enabled" value="1" @checked(old('pilot_security_updates_enabled', $site->pilot_security_updates_enabled))
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="block font-medium text-slate-900">Prepare security updates automatically</span>
                                <span class="block text-xs leading-5 text-slate-500 mt-0.5">Lifna checks nightly for Composer security advisories, prepares the
                                    fix on an isolated branch, tests it in a temporary environment and tells you when it is ready to review.</span>
                            </span>
                        </label>
                        <x-button variant="primary" size="sm" icon="lucide:save">Save security updates setting</x-button>
                    </form>
                </x-card>

                <x-card id="access" class="scroll-mt-6" title="Access and search visibility"
                    subtitle="Control crawler indexing and restrict who can view tenant sites.">
                    <x-slot:actions>
                        <x-badge :tone="$accessRestricted ? 'warning' : 'neutral'" :icon="$accessRestricted ? 'lucide:lock' : 'lucide:globe'">
                            {{ $accessRestricted ? 'Restricted' : 'Public' }}</x-badge>
                    </x-slot:actions>
                    <form method="POST" action="{{ route('sites.access.save', $site->slug) }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="hide_from_search_engines" value="0">
                        <label class="flex items-start gap-3 text-sm cursor-pointer rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                            <input type="checkbox" name="hide_from_search_engines" value="1" @checked(old('hide_from_search_engines', $site->hide_from_search_engines))
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="block font-medium text-slate-900">Hide this site from search engines</span>
                                <span class="block text-xs text-slate-500 mt-0.5">Adds a no-index HTTP header across all environments.</span>
                            </span>
                        </label>

                        <label class="block">
                            <span class="block text-sm font-medium text-slate-900">Allowed viewer IPs</span>
                            <span class="block text-xs text-slate-500 mt-0.5 mb-2">
                                {{ $accessRestricted ? 'Only these addresses can view the site.' : 'Anyone can view the site. Add addresses to restrict access.' }}
                            </span>
                            <textarea name="access_allowed_ips" rows="4"
                                class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">{{ $accessAllowedIpsText }}</textarea>
                            <span class="block text-xs text-slate-500 mt-1">One per line. Supports IPv4, IPv6, and CIDR ranges, for example
                                <code class="font-mono">203.0.113.10</code> or <code class="font-mono">198.51.100.0/24</code>.</span>
                            @error('access_allowed_ips')
                                <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                            @enderror
                        </label>

                        <x-button variant="primary" size="sm">Save access settings</x-button>
                    </form>
                </x-card>
            </section>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const links = document.querySelectorAll('[data-settings-nav-link]');
            const activeClasses = ['bg-white', 'text-purple-700', 'font-semibold', 'shadow-sm'];
            const setActive = (id) => {
                links.forEach((link) => {
                    const active = link.dataset.settingsNavLink === id;
                    activeClasses.forEach((cls) => link.classList.toggle(cls, active));
                    link.toggleAttribute('aria-current', active);
                });
            };
            const sections = [...new Set([...links].map((link) => link.dataset.settingsNavLink))]
                .map((id) => document.getElementById(id))
                .filter(Boolean);
            const observer = new IntersectionObserver((entries) => {
                const visible = entries.filter((entry) => entry.isIntersecting)
                    .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
                if (visible.length) {
                    setActive(visible[0].target.id);
                }
            }, {
                rootMargin: '0px 0px -60% 0px'
            });
            sections.forEach((section) => observer.observe(section));
            setActive(location.hash.slice(1) || sections[0]?.id);
        });
    </script>

    @if ($site->isFree())
        <x-confirm-modal id="plan-modal-{{ $site->slug }}" title="Activate your Live site plan"
            message="Custom domains, production limits and paid add-ons for this site. Billing starts today and ends your free trial." :confirmLabel="$needsCardToActivate ? 'Add card and activate — £25/mo' : 'Activate — £25/mo'"
            confirmTone="primary" cancelLabel="Maybe later" :action="route('sites.billing.activate', $site->slug)">
            <x-slot:extra>
                <ul class="space-y-1.5 text-sm text-slate-700">
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        Paid add-ons such as Meilisearch and RabbitMQ</li>
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        Custom domain + SSL</li>
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        20,000 visits/month</li>
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        5 GB storage</li>
                </ul>
                @if ($needsCardToActivate)
                    <p class="mt-3 flex items-center gap-2 text-xs text-slate-500"><iconify-icon icon="lucide:lock" class="flex-shrink-0"></iconify-icon>
                        You'll enter your card details on Stripe's secure page next.</p>
                @endif
            </x-slot:extra>
        </x-confirm-modal>
    @endif

    @vite(['resources/js/command-editor.js', 'resources/js/env-var-editor.js'])
</x-app-layout>
