@php
    $accessAllowedIps = $site->accessAllowedIps();
    $accessAllowedIpsText = old('access_allowed_ips', implode("\n", $accessAllowedIps));
    $accessRestricted = count($accessAllowedIps) > 0;
    $settingsTabs = \App\Services\AppNavigation::SETTINGS_SECTIONS;
    // Older links point at a section by its anchor, so each anchor knows which tab holds it.
    $sectionTabs = [
        'variables' => 'variables',
        'runtime' => 'services',
        'add-ons' => 'services',
        'resources' => 'services',
        'logs' => 'email',
        'performance' => 'email',
        'new-relic' => 'email',
        'github' => 'email',
        'build-commands' => 'build',
        'previews' => 'build',
        'repository' => 'build',
        'workers' => 'workers',
        'jobs' => 'workers',
        'email' => 'email',
        'security-updates' => 'access',
        'access' => 'access',
        'support-access' => 'access',
        'plan' => 'plan',
        'staging-server' => 'plan',
        'site-details' => 'plan',
        'team' => 'plan',
        'export' => 'export',
        'delete' => 'export',
    ];
    $activeTab = array_key_exists((string) request('tab'), $settingsTabs) ? (string) request('tab') : (request()->has('vars') ? 'variables' : 'plan');
@endphp

<x-app-layout :title="$site->name . ' settings'" :currentSite="$site">
    <x-page-header title="Settings" subtitle="How the site is built, configured and who can reach it." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Settings'],
    ]" />

    <x-lifna::tabs label="Settings sections" :select="true" class="mb-6" data-settings-nav>
        @foreach ($settingsTabs as $tabKey => $tabLabel)
            <x-lifna::tab :href="route('sites.settings', [$site->slug, 'tab' => $tabKey, ...app(\App\Services\SelectedEnvironment::class)->parameters($site)])" :active="$activeTab === $tabKey" data-settings-tab="{{ $tabKey }}">{{ $tabLabel }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    @php $managedCopy = $settingsEnv?->type === 'update' && in_array($activeTab, ['build', 'variables', 'workers'], true); @endphp
    @if ($managedCopy)
        <x-partials.environment-picker :environments="$settingsEnvironments" :env="$settingsEnv" :keep="['tab' => $activeTab]" />
        <x-lifna::empty-state :level="2" icon="lucide:shield-check" title="Lifna sets this copy up itself" data-managed-copy
            description="It uses the settings of the environment it was copied from and is removed when the update is finished, so there is nothing to change here. Choose another environment to edit its settings." />
    @endif
    @if (in_array($activeTab, ['plan', 'services', 'email', 'access', 'export', 'build'], true) && !$managedCopy)
        <div class="mb-5">
            @include('sites.partials.settings-scope', [
                'note' => match ($activeTab) {
                    'services' => 'Every environment uses these. One environment can run a different PHP version, set on its own page.',
                    'build' => 'The repository is shared by every environment. The commands below it belong to the environment you choose.',
                    'export' => 'Exports are made from one environment. Deleting removes all of them.',
                    default => null,
                },
            ])
        </div>
    @endif
    <div @class(['min-w-0', 'hidden' => $managedCopy])>
        <div data-settings-panel="variables" @class(['hidden' => $activeTab !== 'variables'])>
            @if ($activeTab === 'variables' && !$managedCopy)
                @include('sites.partials.settings-variables')
            @endif
        </div>
        <div data-settings-panel="workers" @class(['hidden' => $activeTab !== 'workers'])>
            @if ($activeTab === 'workers' && $workersTab !== null && !$managedCopy)
                @include('sites.partials.settings-workers')
            @endif
        </div>
        <div data-settings-panel="services" @class(['max-w-4xl space-y-4', 'hidden' => $activeTab !== 'services'])>
            @include('sites.partials.services-list')
            @if ($resourcePresets !== null)
                @include('sites.partials.settings-resources')
            @endif
        </div>
        <div data-settings-panel="build" @class(['space-y-4', 'hidden' => $activeTab !== 'build'])>
            @if ($activeTab === 'build')
                @include('sites.partials.repository-card', ['site' => $site, 'repository' => $repository])
            @endif
            @if ($activeTab === 'build' && $settingsEnv !== null && !$managedCopy)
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
        <div data-settings-panel="email" @class(['max-w-4xl', 'hidden' => $activeTab !== 'email'])>
            @include('sites.partials.settings-integrations')
        </div>
        <div data-settings-panel="access" @class(['max-w-4xl space-y-4', 'hidden' => $activeTab !== 'access'])>
            <x-card :level="2" id="support-access" class="scroll-mt-6" title="Support access"
                subtitle="Lifna can't open this site unless you allow it. You choose for how long and can see what they opened.">
                <x-button variant="secondary" size="sm" icon="lucide:life-buoy" :href="route('sites.support-access', $site->slug)">Manage support access</x-button>
            </x-card>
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
                subtitle="Keep the site out of search engines, or limit who can open it.">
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
        <div data-settings-panel="plan" @class(['max-w-4xl space-y-4', 'hidden' => $activeTab !== 'plan'])>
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
            <section id="plan" class="scroll-mt-6" aria-label="Plan">
                @include('sites.partials.plan', [
                    'site' => $site,
                    'billingDeal' => app(\App\Services\BillingDealResolver::class)->effectiveFor($site),
                ])
            </section>
            @if ($site->isDedicated())
                @include('sites.partials.settings-staging-server')
            @endif
        </div>
        <div data-settings-panel="export" @class(['max-w-4xl space-y-4', 'hidden' => $activeTab !== 'export'])>
            <x-lifna::card id="export" class="scroll-mt-6" title="Export a copy" :level="2"
                subtitle="Download the database, files and code, to keep your own copy or work on the site locally.">
                <x-lifna::button variant="secondary" icon="lucide:download" :href="route('exports.create', array_filter([$site->slug, 'tab' => 'export', 'env' => $settingsEnv?->slug]))">Export the site</x-lifna::button>
            </x-lifna::card>
            <x-lifna::card id="delete" class="scroll-mt-6" title="Delete this site" :level="2" tone="danger"
                subtitle="Removes the site, its environments, containers and database. This cannot be undone." data-site-delete>
                <x-lifna::button variant="danger" icon="lucide:trash-2" type="button" onclick="openConfirmModal('delete-site-{{ $site->slug }}')">Delete
                    this site</x-lifna::button>
                <x-confirm-modal :id="'delete-site-' . $site->slug" :title="'Delete ' . $site->name . '?'"
                    message="This immediately removes the containers, volumes and database. This cannot be undone." confirmLabel="Delete this site"
                    :action="route('sites.destroy', $site->slug)" method="DELETE">
                    <x-slot:form>
                        <x-confirm-name id="delete-site-name" what="site name" :name="$site->name" />
                    </x-slot:form>
                </x-confirm-modal>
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
            // Saving, and links from other pages, come back to one integration, so its form opens again.
            target?.querySelector(':scope > details')?.setAttribute('open', '');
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
