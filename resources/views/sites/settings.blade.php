@php
    $accessAllowedIps = $site->accessAllowedIps();
    $accessAllowedIpsText = old('access_allowed_ips', implode("\n", $accessAllowedIps));
    $accessRestricted = count($accessAllowedIps) > 0;
    $emailSummary = !$site->email_sending_enabled ? 'Off' : ($site->email_use_platform_relay ? 'Lifna relay' : 'Custom SMTP');
    $settingsTabs = [
        'variables' => 'Variables and secrets',
        'workers' => 'Workers and jobs',
        'build' => 'Build and deploy',
        'services' => 'Services',
        'email' => 'Email',
        'access' => 'Access',
        'plan' => 'Plan and details',
        'export' => 'Export and delete',
    ];
    // Older links point at a section by its anchor, so each anchor knows which tab holds it.
    $sectionTabs = [
        'variables' => 'variables',
        'runtime' => 'services',
        'add-ons' => 'services',
        'logs' => 'services',
        'performance' => 'services',
        'build-commands' => 'build',
        'previews' => 'build',
        'workers' => 'workers',
        'jobs' => 'workers',
        'email' => 'email',
        'security-updates' => 'access',
        'access' => 'access',
        'plan' => 'plan',
        'site-details' => 'plan',
        'team' => 'plan',
        'export' => 'export',
        'delete' => 'export',
    ];
    $activeTab = array_key_exists((string) request('tab'), $settingsTabs) ? (string) request('tab') : 'variables';
@endphp

<x-app-layout :title="$site->name . ' settings'" :currentSite="$site">
    <x-page-header title="Settings" subtitle="How the site is built, configured and who can reach it." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Settings'],
    ]" />

    <x-lifna::tabs label="Settings sections" :select="true" class="mb-6" data-settings-nav>
        @foreach ($settingsTabs as $tabKey => $tabLabel)
            <x-lifna::tab :href="route(
                'sites.settings',
                array_filter([$site->slug, 'tab' => $tabKey, 'env' => in_array($tabKey, ['variables', 'workers', 'build'], true) ? $settingsEnv?->slug : null]),
            )" :active="$activeTab === $tabKey" data-settings-tab="{{ $tabKey }}">{{ $tabLabel }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    <div class="min-w-0">
        <div data-settings-panel="variables" @class(['hidden' => $activeTab !== 'variables'])>
            @if ($activeTab === 'variables')
                @include('sites.partials.settings-variables')
            @endif
        </div>
        <div data-settings-panel="workers" @class(['hidden' => $activeTab !== 'workers'])>
            @if ($activeTab === 'workers' && $workersTab !== null)
                @include('sites.partials.settings-workers')
            @endif
        </div>
        <div data-settings-panel="services" @class(['space-y-4', 'hidden' => $activeTab !== 'services'])>
            @include('sites.partials.services-list')
            @include('sites._monitoring_cards')
        </div>
        <div data-settings-panel="build" @class(['space-y-4', 'hidden' => $activeTab !== 'build'])>
            @if ($activeTab === 'build' && $settingsEnv !== null)
                @include('sites.partials.settings-build')
            @endif
            <x-card :level="2" id="previews" class="scroll-mt-6" title="Previews"
                subtitle="Branch previews stop on their own so they don't keep running when nobody is testing.">
                <x-slot:actions>
                    <x-badge tone="neutral" icon="lucide:timer">{{ $site->previewAutoStopLabel() }}</x-badge>
                </x-slot:actions>
                <form method="POST" action="{{ route('sites.previews.save', $site->slug) }}" class="space-y-4">
                    @csrf
                    <div>
                        <x-lifna::label for="preview-auto-stop">Stop previews after</x-lifna::label>
                        <x-lifna::select id="preview-auto-stop" name="preview_auto_stop_minutes" class="max-w-xs">
                            @foreach (\App\Models\Site::PREVIEW_AUTO_STOP_OPTIONS as $minutes => $label)
                                <option value="{{ $minutes }}" @selected((int) old('preview_auto_stop_minutes', $site->preview_auto_stop_minutes) === $minutes)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                        <p class="mt-1 text-xs leading-5 text-fg-muted">Counted from when a preview starts. A stopped preview keeps its data, and you can start
                            it again from its environment page.</p>
                        @error('preview_auto_stop_minutes')
                            <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                        @enderror
                    </div>
                    <input type="hidden" name="preview_automation" value="1">
                    <fieldset class="space-y-3" data-preview-automation>
                        <legend class="text-sm font-medium text-fg">Automation</legend>
                        @foreach ([['preview_auto_start', 'Start a preview for each Lifna Pilot pull request', "Off: Pilot's pull requests wait until someone starts a preview."], ['preview_auto_deploy', 'Deploy pushes to running previews straight away', 'Off: new commits wait on the preview until someone deploys them.'], ['preview_cleanup_on_close', 'Remove previews when their pull request is merged or closed', 'Only previews made for that pull request are removed when it closes without merging.']] as [$field, $label, $hint])
                            <label class="flex items-start gap-3 text-sm">
                                <input type="checkbox" name="{{ $field }}" value="1" @checked($site->{$field})
                                    class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                <span><span class="block font-medium text-fg">{{ $label }}</span>
                                    <span class="block text-xs leading-5 text-fg-muted">{{ $hint }}</span></span>
                            </label>
                        @endforeach
                    </fieldset>
                    <x-button variant="primary" size="sm" icon="lucide:save">Save preview settings</x-button>
                </form>
            </x-card>
        </div>
        <div data-settings-panel="email" @class(['space-y-4', 'hidden' => $activeTab !== 'email'])>
            <x-card :level="2" id="email" class="scroll-mt-6" title="Outgoing email"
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
                        $site->relay_from_address && $selectedSendingDomain && str_ends_with($site->relay_from_address, '@' . $selectedSendingDomain->domain)
                            ? strstr($site->relay_from_address, '@', true)
                            : 'hello',
                    );
                    $suggestedSendingDomain = 'notifications.' . ($site->custom_domain ? preg_replace('/^www\./', '', $site->custom_domain) : 'example.com');
                    $sendingAs = $site->relayFromName() . ' <' . $site->relayFromAddress() . '>';
                    $emailStatus = match (true) {
                        !$site->email_sending_enabled => [
                            'box' => 'border-line bg-subtle text-fg-muted',
                            'icon' => 'lucide:mail-x',
                            'title' => 'Email is off',
                            'detail' => "Drupal's emails are kept back and never delivered.",
                        ],
                        !$site->email_use_platform_relay => [
                            'box' => 'border-success-line bg-success-soft text-success-fg',
                            'icon' => 'lucide:mail-check',
                            'title' => 'Sending through your own SMTP server',
                            'detail' => $site->smtp_host ?: null,
                        ],
                        $site->relaySenderReady() => [
                            'box' => 'border-success-line bg-success-soft text-success-fg',
                            'icon' => 'lucide:mail-check',
                            'title' => 'Sending as ' . $sendingAs,
                            'detail' => null,
                        ],
                        $selectedSendingDomain !== null && !$selectedSendingDomain->isVerified() => [
                            'box' => 'border-info-line bg-info-soft text-info-fg',
                            'icon' => 'lucide:mail',
                            'title' => 'Sending as ' . $sendingAs,
                            'detail' => "Drupal keeps sending from {$site->relayFromAddress()} until {$selectedSendingDomain->domain} is verified.",
                        ],
                        default => [
                            'box' => 'border-info-line bg-info-soft text-info-fg',
                            'icon' => 'lucide:mail',
                            'title' => 'Sending as ' . $sendingAs,
                            'detail' => 'Add your own domain below if you want email to come from it.',
                        ],
                    };
                @endphp
                <form id="email-settings" method="POST" action="{{ route('sites.email.save', $site->slug) }}" class="space-y-5">
                    @csrf
                    <div data-email-status class="flex items-start gap-3 rounded-card border px-4 py-3 text-sm {{ $emailStatus['box'] }}">
                        <iconify-icon icon="{{ $emailStatus['icon'] }}" class="mt-0.5 text-lg"></iconify-icon>
                        <span class="min-w-0">
                            <span class="block font-medium break-words">{{ $emailStatus['title'] }}</span>
                            @if ($emailStatus['detail'])
                                <span class="mt-0.5 block text-xs">{{ $emailStatus['detail'] }}</span>
                            @endif
                        </span>
                    </div>

                    <input type="hidden" name="email_sending_enabled" value="0">
                    <label class="flex items-center gap-3 text-sm cursor-pointer">
                        <input type="checkbox" name="email_sending_enabled" value="1" @checked(old('email_sending_enabled', $site->email_sending_enabled))
                            class="rounded border-line-control text-accent-fg focus:ring-accent">
                        <span class="font-medium text-fg">Allow this site to send email</span>
                    </label>

                    <fieldset class="space-y-2">
                        <legend class="mb-2 text-xs font-medium text-fg-muted">Send with</legend>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <label
                                class="flex items-start gap-3 rounded-card border border-line px-4 py-3 cursor-pointer has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft/40">
                                <input type="radio" name="mode" value="platform" @checked($emailMode === 'platform')
                                    class="mt-1 text-accent-fg focus:ring-accent">
                                <span>
                                    <span class="block font-medium text-fg">Lifna <span class="text-xs font-normal text-fg-muted">(recommended)</span></span>
                                    <span class="block text-xs text-fg-muted mt-0.5">Nothing to set up.
                                        {{ number_format(config('lifna.platform_smtp.monthly_quota')) }} emails a month included.</span>
                                    @if (str_contains((string) config('lifna.platform_smtp.host'), 'resend.com'))
                                        <span class="mt-1 flex items-center gap-1.5 text-xs text-fg-muted" data-email-provider="resend">Delivered by
                                            <x-lifna::brand-logo brand="resend" size="xs" />Resend</span>
                                    @endif
                                </span>
                            </label>
                            <label
                                class="flex items-start gap-3 rounded-card border border-line px-4 py-3 cursor-pointer has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft/40">
                                <input type="radio" name="mode" value="custom" @checked($emailMode === 'custom') class="mt-1 text-accent-fg focus:ring-accent">
                                <span>
                                    <span class="block font-medium text-fg">My own SMTP server</span>
                                    <span class="block text-xs text-fg-muted mt-0.5">For when you already use a mail provider.</span>
                                </span>
                            </label>
                        </div>
                    </fieldset>

                    <div data-email-platform-details class="space-y-5 {{ $emailMode === 'platform' ? '' : 'hidden' }}">
                        <section class="rounded-card border border-line" aria-labelledby="sending-domains-heading">
                            <div class="flex flex-col gap-1 border-b border-line px-4 py-3">
                                <h3 id="sending-domains-heading" class="text-sm font-semibold text-fg">Sending domain <span
                                        class="font-normal text-fg-muted">(optional)</span></h3>
                                <p class="text-xs text-fg-muted">Send from your own domain instead of Lifna's. We suggest
                                    <code class="font-mono">{{ $suggestedSendingDomain }}</code>, so it never clashes with your team's own email.
                                </p>
                            </div>

                            @foreach ($sendingDomains as $sendingDomain)
                                @php
                                    $records = $sendingDomain->records();
                                    $failing = $sendingDomain->failingRecords();
                                    $alternative = $sendingDomain->registeredElsewhere() ? $sendingDomain->suggestedAlternative() : null;
                                @endphp
                                <div class="border-b border-line px-4 py-4 space-y-3" data-sending-domain="{{ $sendingDomain->domain }}">
                                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <label class="flex min-w-0 items-start gap-3 {{ $sendingDomains->count() > 1 ? 'cursor-pointer' : '' }}">
                                            @if ($sendingDomains->count() > 1)
                                                <input type="radio" name="sending_domain_id" value="{{ $sendingDomain->id }}"
                                                    @checked($selectedSendingDomainId === $sendingDomain->id) class="mt-1 text-accent-fg focus:ring-accent"
                                                    aria-label="Send from {{ $sendingDomain->domain }}">
                                            @else
                                                <input type="hidden" name="sending_domain_id" value="{{ $sendingDomain->id }}">
                                                <iconify-icon icon="lucide:globe" class="mt-0.5 text-base text-fg-subtle"></iconify-icon>
                                            @endif
                                            <span class="min-w-0 space-y-1">
                                                <span class="flex flex-wrap items-center gap-2">
                                                    <code class="truncate font-mono text-sm font-medium text-fg">{{ $sendingDomain->domain }}</code>
                                                    <x-badge :tone="$sendingDomain->registeredElsewhere() ? 'warning' : $sendingDomain->statusTone()"
                                                        :pulse="$sendingDomain->isVerifying()">{{ $sendingDomain->registeredElsewhere() ? 'In use elsewhere' : $sendingDomain->statusLabel() }}</x-badge>
                                                </span>
                                                @if ($sendingDomain->last_checked_at && !$sendingDomain->registeredElsewhere())
                                                    <span class="block text-xs text-fg-muted">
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
                                            class="flex flex-col gap-3 rounded-card border border-line bg-subtle px-3 py-3 text-xs text-fg sm:flex-row sm:items-center sm:justify-between">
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
                                        <p
                                            class="flex items-start gap-1.5 rounded-card border border-danger-line bg-danger-soft px-3 py-2 text-xs text-danger-fg">
                                            <iconify-icon icon="lucide:x-circle" class="mt-0.5"></iconify-icon><span>{{ $sendingDomain->check_error }}</span>
                                        </p>
                                    @elseif ($sendingDomain->hasFailed() && $failing !== [])
                                        <p
                                            class="flex items-start gap-1.5 rounded-card border border-danger-line bg-danger-soft px-3 py-2 text-xs text-danger-fg">
                                            <iconify-icon icon="lucide:x-circle"
                                                class="mt-0.5"></iconify-icon><span>{{ count($failing) === 1 ? '1 record' : count($failing) . ' records' }}
                                                didn't pass. Fix
                                                {{ count($failing) === 1 ? 'it' : 'them' }} at your DNS provider, then verify again.</span>
                                        </p>
                                    @elseif (!$sendingDomain->isVerified() && $records !== [])
                                        <p class="text-xs text-fg-muted">Copy these records into your DNS provider, then click
                                            <span class="font-medium">Verify records</span>. DNS changes can take a while to show up.
                                        </p>
                                    @endif

                                    @if ($records !== [] && !$sendingDomain->registeredElsewhere())
                                        <details class="group overflow-hidden rounded-card border border-line"
                                            @unless ($sendingDomain->isVerified()) open @endunless>
                                            <summary
                                                class="flex cursor-pointer list-none items-center gap-2 bg-subtle px-3 py-2 text-xs font-medium text-fg-muted">
                                                <iconify-icon icon="lucide:chevron-right"
                                                    class="text-sm text-fg-subtle transition-transform group-open:rotate-90"></iconify-icon>
                                                {{ $sendingDomain->isVerified() ? 'All ' . count($records) . ' DNS records verified' : count($records) . ' DNS records' }}
                                            </summary>
                                            <div class="overflow-x-auto border-t border-line">
                                                <table class="w-full min-w-[640px] text-left text-xs">
                                                    <thead class="bg-subtle text-fg-muted">
                                                        <tr>
                                                            <th class="px-3 py-2 font-medium w-16">Type</th>
                                                            <th class="px-3 py-2 font-medium">Name</th>
                                                            <th class="px-3 py-2 font-medium">Value</th>
                                                            <th class="px-3 py-2 font-medium w-14">Priority</th>
                                                            <th class="px-3 py-2 font-medium w-24">Status</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-line bg-surface text-fg-muted">
                                                        @foreach ($records as $record)
                                                            <tr class="align-top">
                                                                <td class="px-3 py-2"><code class="font-mono">{{ $record['type'] ?? 'TXT' }}</code></td>
                                                                <td class="px-3 py-2">
                                                                    <span class="flex items-start gap-1.5">
                                                                        <code class="whitespace-nowrap font-mono">{{ $record['name'] ?? '@' }}</code>
                                                                        <button type="button" data-copy-value="{{ $record['name'] ?? '@' }}"
                                                                            class="shrink-0 text-fg-subtle hover:text-fg-muted" aria-label="Copy name">
                                                                            <iconify-icon icon="lucide:copy"></iconify-icon>
                                                                        </button>
                                                                    </span>
                                                                </td>
                                                                <td class="px-3 py-2">
                                                                    <span class="flex items-start gap-1.5">
                                                                        <code class="break-all font-mono"
                                                                            title="{{ $record['value'] ?? '' }}">{{ $record['value'] ?? '' }}</code>
                                                                        <button type="button" data-copy-value="{{ $record['value'] ?? '' }}"
                                                                            class="shrink-0 text-fg-subtle hover:text-fg-muted" aria-label="Copy value">
                                                                            <iconify-icon icon="lucide:copy"></iconify-icon>
                                                                        </button>
                                                                    </span>
                                                                </td>
                                                                <td class="px-3 py-2 font-mono text-fg-muted">{{ $record['priority'] ?? '' }}</td>
                                                                <td class="px-3 py-2">
                                                                    <x-badge
                                                                        :tone="\App\Models\SiteSendingDomain::toneFor($record['status'] ?? null)">{{ \App\Models\SiteSendingDomain::labelFor($record['status'] ?? null) }}</x-badge>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                            <p class="break-words border-t border-line bg-subtle px-3 py-2 text-xs text-fg-muted [overflow-wrap:anywhere]">
                                                Recommended: a DMARC record too, <code class="font-mono">TXT _dmarc.{{ $sendingDomain->domain }}</code>
                                                with <code class="font-mono">v=DMARC1; p=none;</code>
                                            </p>
                                        </details>
                                    @endif
                                </div>
                            @endforeach

                            <details class="group px-4 py-4" @if ($sendingDomains->isEmpty() || $errors->sendingDomain->any()) open @endif>
                                <summary
                                    class="{{ $sendingDomains->isEmpty() ? 'hidden' : 'flex' }} cursor-pointer list-none items-center gap-1.5 text-xs font-medium text-accent-fg hover:text-accent-fg">
                                    <iconify-icon icon="lucide:plus"></iconify-icon> Add another domain
                                </summary>
                                <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start {{ $sendingDomains->isEmpty() ? '' : 'mt-3' }}">
                                    <label class="block">
                                        <span class="sr-only">Domain</span>
                                        <x-lifna::input type="text" name="domain" form="sending-domain-add" value="{{ old('domain') }}"
                                            placeholder="{{ $sendingDomains->isEmpty() ? $suggestedSendingDomain : 'notifications.example.com' }}"
                                            autocomplete="off" spellcheck="false" class="font-mono" />
                                        <x-field-error :messages="$errors->sendingDomain->get('domain')" class="text-xs" />
                                    </label>
                                    <x-button :variant="$sendingDomains->isEmpty() ? 'primary' : 'secondary'" size="sm" icon="lucide:plus" form="sending-domain-add" class="sm:mt-0.5">Add
                                        domain</x-button>
                                </div>
                                <label class="mt-2 flex items-center gap-2 text-xs text-fg-muted">
                                    Sent from
                                    <x-lifna::select name="region" form="sending-domain-add">
                                        @foreach (\App\Models\SiteSendingDomain::REGIONS as $value => $label)
                                            <option value="{{ $value }}" @selected(old('region', config('lifna.resend.region')) === $value)>{{ $label }}</option>
                                        @endforeach
                                    </x-lifna::select>
                                </label>
                            </details>
                        </section>

                        <section class="rounded-card border border-line p-4 space-y-4" aria-labelledby="sender-heading">
                            <h3 id="sender-heading" class="text-sm font-semibold text-fg">Sender</h3>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="block min-w-0">
                                    <span class="block text-xs font-medium text-fg-muted mb-1">From address</span>
                                    @if ($selectedSendingDomain)
                                        <span
                                            class="flex rounded-control border border-line-control focus-within:border-accent focus-within:ring-2 focus-within:ring-accent/25">
                                            <x-lifna::input type="text" name="relay_from_local" value="{{ $relayFromLocal }}" autocomplete="off"
                                                class="min-w-0 !border-0 focus:!ring-0" />
                                            <span data-sender-suffix
                                                class="flex min-w-0 max-w-[65%] items-center truncate rounded-r-lg border-l border-line bg-subtle px-3 text-sm text-fg-muted">{{ '@' . $selectedSendingDomain->domain }}</span>
                                        </span>
                                        <x-field-error :messages="$errors->get('relay_from_local')" class="text-xs" />
                                    @else
                                        <x-lifna::input type="text" value="{{ $site->relayFromAddress() }}" disabled />
                                        <span class="block text-xs text-fg-muted mt-1">Add a sending domain to send as your own address.</span>
                                    @endif
                                </label>
                                <label class="block min-w-0">
                                    <span class="block text-xs font-medium text-fg-muted mb-1">From name</span>
                                    <x-lifna::input type="text" name="relay_from_name" value="{{ old('relay_from_name', $site->relay_from_name) }}"
                                        placeholder="{{ $site->name }}" />
                                </label>
                            </div>

                            <details class="group text-xs">
                                <summary class="flex cursor-pointer list-none items-center gap-1.5 text-fg-muted hover:text-fg-muted">
                                    <iconify-icon icon="lucide:chevron-right" class="transition-transform group-open:rotate-90"></iconify-icon>
                                    Technical details
                                </summary>
                                <dl class="mt-2 divide-y divide-line rounded-card border border-line">
                                    <div class="flex flex-col gap-1 px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between">
                                        <dt class="text-fg-muted">Sending key</dt>
                                        <dd class="text-fg-muted sm:text-right">
                                            @if ($site->resend_api_key_id)
                                                <code class="font-mono">lifna-{{ $site->slug }}</code>
                                                <span class="text-fg-muted">· can only send, and only as
                                                    {{ substr(strrchr($site->relayFromAddress(), '@'), 1) }}</span>
                                            @else
                                                <span class="text-fg-muted">Created for this site when you save</span>
                                            @endif
                                        </dd>
                                    </div>
                                    <div class="flex flex-col gap-1 px-3 py-2.5 sm:flex-row sm:items-start sm:justify-between">
                                        <dt class="text-fg-muted">Environment variables</dt>
                                        <dd class="font-mono text-fg-muted sm:text-right">RESEND_API_KEY · MAIL_FROM_ADDRESS · MAIL_FROM_NAME</dd>
                                    </div>
                                </dl>
                            </details>
                        </section>
                    </div>
                    <div data-email-custom-details class="rounded-card border border-line p-4 space-y-4 {{ $emailMode === 'custom' ? '' : 'hidden' }}">
                        <h3 class="text-sm font-semibold text-fg">Custom SMTP details</h3>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <label class="block">
                                <span class="block text-xs font-medium text-fg-muted mb-1">Host</span>
                                <x-lifna::input type="text" name="smtp_host" value="{{ old('smtp_host', $site->smtp_host) }}"
                                    placeholder="smtp.example.com" class="font-mono" />
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-fg-muted mb-1">Port</span>
                                <x-lifna::input type="number" name="smtp_port" value="{{ old('smtp_port', $site->smtp_port ?: 587) }}"
                                    class="font-mono" />
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-fg-muted mb-1">Username</span>
                                <x-lifna::input type="text" name="smtp_username" value="{{ old('smtp_username', $site->smtp_username) }}"
                                    autocomplete="off" class="font-mono" />
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-fg-muted mb-1">Password</span>
                                <x-lifna::input type="password" name="smtp_password"
                                    placeholder="{{ $site->smtp_password ? 'Leave blank to keep current password' : '' }}" autocomplete="new-password"
                                    class="font-mono" />
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-fg-muted mb-1">Encryption</span>
                                <x-lifna::select name="smtp_encryption">
                                    @foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL/TLS', 'none' => 'None'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('smtp_encryption', $site->smtp_encryption ?: 'tls') === $value)>{{ $label }}</option>
                                    @endforeach
                                </x-lifna::select>
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-fg-muted mb-1">From address</span>
                                <x-lifna::input type="email" name="smtp_from_address" value="{{ old('smtp_from_address', $site->smtp_from_address) }}"
                                    placeholder="noreply@example.com" />
                            </label>
                            <label class="block sm:col-span-2">
                                <span class="block text-xs font-medium text-fg-muted mb-1">From name</span>
                                <x-lifna::input type="text" name="smtp_from_name" value="{{ old('smtp_from_name', $site->smtp_from_name) }}"
                                    placeholder="{{ $site->name }}" />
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
        </div>
        <div data-settings-panel="access" @class(['space-y-4', 'hidden' => $activeTab !== 'access'])>
            <x-card :level="2" id="security-updates" class="scroll-mt-6" title="Security updates"
                subtitle="Automatically detect, prepare and test Drupal security updates.">
                <x-slot:actions>
                    <x-badge :tone="$site->pilot_security_updates_enabled ? 'success' : 'neutral'">{{ $site->pilot_security_updates_enabled ? 'On' : 'Off' }}</x-badge>
                </x-slot:actions>
                <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="pilot_security_updates_enabled" value="0">
                    <label class="flex items-start gap-3 cursor-pointer rounded-card border border-line bg-subtle px-4 py-3 text-sm">
                        <input type="checkbox" name="pilot_security_updates_enabled" value="1" @checked(old('pilot_security_updates_enabled', $site->pilot_security_updates_enabled))
                            class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                        <span>
                            <span class="block font-medium text-fg">Prepare security updates automatically</span>
                            <span class="block text-xs leading-5 text-fg-muted mt-0.5">Lifna checks nightly for Composer security advisories, prepares the
                                fix on an isolated branch, tests it in a temporary environment and tells you when it is ready to review.</span>
                        </span>
                    </label>
                    <x-button variant="primary" size="sm" icon="lucide:save">Save security updates setting</x-button>
                </form>
            </x-card>
            <x-card :level="2" id="access" class="scroll-mt-6" title="Access and search visibility"
                subtitle="Control crawler indexing and restrict who can view tenant sites.">
                <x-slot:actions>
                    <x-badge :tone="$accessRestricted ? 'warning' : 'neutral'" :icon="$accessRestricted ? 'lucide:lock' : 'lucide:globe'">
                        {{ $accessRestricted ? 'Restricted' : 'Public' }}</x-badge>
                </x-slot:actions>
                <form method="POST" action="{{ route('sites.access.save', $site->slug) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="hide_from_search_engines" value="0">
                    <label class="flex items-start gap-3 text-sm cursor-pointer rounded-card border border-line bg-subtle px-4 py-3">
                        <input type="checkbox" name="hide_from_search_engines" value="1" @checked(old('hide_from_search_engines', $site->hide_from_search_engines))
                            class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                        <span>
                            <span class="block font-medium text-fg">Hide this site from search engines</span>
                            <span class="block text-xs text-fg-muted mt-0.5">Adds a no-index HTTP header across all environments.</span>
                        </span>
                    </label>

                    <label class="block">
                        <span class="block text-sm font-medium text-fg">Allowed viewer IPs</span>
                        <span class="block text-xs text-fg-muted mt-0.5 mb-2">
                            {{ $accessRestricted ? 'Only these addresses can view the site.' : 'Anyone can view the site. Add addresses to restrict access.' }}
                        </span>
                        <x-lifna::textarea name="access_allowed_ips" rows="4" class="font-mono">{{ $accessAllowedIpsText }}</x-lifna::textarea>
                        <span class="block text-xs text-fg-muted mt-1">One per line. Supports IPv4, IPv6, and CIDR ranges, for example
                            <code class="font-mono">203.0.113.10</code> or <code class="font-mono">198.51.100.0/24</code>.</span>
                        @error('access_allowed_ips')
                            <span class="mt-1 block text-xs text-danger-fg">{{ $message }}</span>
                        @enderror
                    </label>

                    <x-button variant="primary" size="sm">Save access settings</x-button>
                </form>
            </x-card>
        </div>
        <div data-settings-panel="plan" @class(['space-y-4', 'hidden' => $activeTab !== 'plan'])>
            <section id="plan" class="scroll-mt-6" aria-label="Plan">
                @include('sites.partials.plan', [
                    'site' => $site,
                    'billingDeal' => app(\App\Services\BillingDealResolver::class)->effectiveFor($site),
                ])
            </section>
            <x-card :level="2" id="site-details" class="scroll-mt-6" title="Site details"
                subtitle="Change the display name shown in Lifna. The site URL stays the same.">
                <form method="POST" action="{{ route('sites.name.update', $site->slug) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    @csrf
                    @method('PATCH')
                    <label class="block flex-1">
                        <span class="block text-xs font-medium text-fg-muted mb-1">Site name</span>
                        <x-lifna::input type="text" name="site_name" value="{{ old('site_name', $site->name) }}" required maxlength="80" />
                        @error('site_name')
                            <span class="mt-1 block text-xs text-danger-fg">{{ $message }}</span>
                        @enderror
                    </label>
                    <x-button variant="primary" size="sm" icon="lucide:save" class="sm:mb-0.5">Save site name</x-button>
                </form>
            </x-card>

            @php
                $teamChoices = auth()->user()->teams()->orderBy('name')->get()->filter(fn($t) => $t->membership->role->canChangeSites());
            @endphp
            <x-card :level="2" id="team" class="scroll-mt-6" title="Team"
                subtitle="Everyone in the team can see this site. Developers and above can deploy and change it.">
                @can('delete', $site)
                    <form method="POST" action="{{ route('sites.team.update', $site->slug) }}" data-site-team-form
                        class="flex flex-col gap-3 sm:flex-row sm:items-end">
                        @csrf
                        @method('PATCH')
                        <label class="block flex-1">
                            <span class="block text-xs font-medium text-fg-muted mb-1">Owned by</span>
                            <x-lifna::select name="team_id">
                                <option value="" @selected(!$site->team_id)>{{ $site->user?->name ?? 'Creator' }} (personal)</option>
                                @foreach ($teamChoices as $choice)
                                    <option value="{{ $choice->id }}" @selected($site->team_id === $choice->id)>{{ $choice->name }}</option>
                                @endforeach
                                @if ($site->team && !$teamChoices->contains('id', $site->team_id))
                                    <option value="{{ $site->team_id }}" selected>{{ $site->team->name }}</option>
                                @endif
                            </x-lifna::select>
                        </label>
                        <x-button variant="primary" size="sm" icon="lucide:arrow-right-left" class="sm:mb-0.5">Move site</x-button>
                    </form>
                    @if ($teamChoices->isEmpty())
                        <p class="mt-3 text-xs text-fg-muted">You're not in a team yet. <a href="{{ route('teams.create') }}"
                                class="font-medium text-accent-fg hover:text-accent-fg">Create a team</a> to share this site.</p>
                    @endif
                @else
                    <p class="text-sm text-fg-muted">{{ $site->team?->name ?? 'Personal' }}</p>
                @endcan
            </x-card>
        </div>
        <div data-settings-panel="export" @class(['space-y-4', 'hidden' => $activeTab !== 'export'])>
            <x-lifna::card id="export" class="scroll-mt-6" title="Export a copy" :level="2"
                subtitle="Download the database and files, for local development or to keep your own copy.">
                <x-lifna::button variant="secondary" icon="lucide:download" :href="route('exports.create', $site->slug)">Export the site</x-lifna::button>
            </x-lifna::card>
            <x-lifna::card id="delete" class="scroll-mt-6" title="Delete this site" :level="2" tone="danger"
                subtitle="Removes the site, its environments, containers and database. This cannot be undone." data-site-delete>
                <x-lifna::button variant="danger" icon="lucide:trash-2" type="button" onclick="openConfirmModal('delete-site-{{ $site->slug }}')">Delete
                    this site</x-lifna::button>
                <x-confirm-modal :id="'delete-site-' . $site->slug" :title="'Delete ' . $site->name . '?'"
                    message="This immediately removes the containers, volumes and database. This cannot be undone." confirmLabel="Delete this site"
                    :action="route('sites.destroy', $site->slug)" method="DELETE" />
            </x-lifna::card>
        </div>
    </div>

    <script>
        (() => {
            // A link to #section on another tab opens that tab, so older bookmarks and links keep working.
            const tabs = @json($sectionTabs);
            const id = location.hash.slice(1);
            const target = id ? document.getElementById(id) : null;
            const panel = target?.closest('[data-settings-panel]');
            if (tabs[id] && tabs[id] !== @json($activeTab) && (!panel || panel.classList.contains('hidden'))) {
                const url = new URL(location.href);
                url.searchParams.set('tab', tabs[id]);
                location.replace(url.toString());
            }
        })();
    </script>

    @if ($site->isFree())
        @php
            $livePrice = '£' . number_format(config()->integer('lifna.base_price_pence') / 100, 0) . '/mo';
            $liveIncludes = [
                'Paid add-ons such as Meilisearch and RabbitMQ',
                'Custom domain and SSL',
                number_format(config()->integer('lifna.usage_limits.visits')) . ' visitors a month',
                number_format(config()->integer('lifna.storage.included_mb') / 1024, 0) . ' GB storage',
            ];
        @endphp
        <x-lifna::confirm-modal id="plan-modal-{{ $site->slug }}" title="Activate the Live plan for this site?"
            message="This is the earlier per-site plan. Billing starts today and ends the free trial." :confirmLabel="($needsCardToActivate ? 'Add card and activate — ' : 'Activate — ') . $livePrice" confirmTone="primary"
            cancelLabel="Maybe later" :action="route('sites.billing.activate', $site->slug)">
            <x-slot:extra>
                <ul class="list-inside list-disc space-y-1.5 text-sm text-fg-muted">
                    @foreach ($liveIncludes as $included)
                        <li>{{ $included }}</li>
                    @endforeach
                </ul>
                @if ($needsCardToActivate)
                    <p class="mt-3 text-xs text-fg-muted">You enter your card details on Stripe's secure page next.</p>
                @endif
            </x-slot:extra>
        </x-lifna::confirm-modal>
    @endif

    @vite(['resources/js/command-editor.js', 'resources/js/env-var-editor.js'])
</x-app-layout>
