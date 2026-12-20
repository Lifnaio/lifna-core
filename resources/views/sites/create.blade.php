@php
    $isFirstSite = $isFirstSite ?? false;
    $githubRepositories = $githubRepositories ?? [];
    $githubError = $githubError ?? null;
    $githubConnected = auth()->user()?->hasGithubConnection();
    $phpVersions = $phpVersions ?? \App\Models\Site::phpVersionsForNewSites();
    $starters = $starters ?? config('lifna.site_starters');
    $sharedRefusals = $sharedRefusals ?? ['new' => null, 'github' => null];
    $githubReadyServerIds = $githubReadyServerIds ?? [];
    $choices = $starters + [
        'github' => [
            'label' => 'Import from GitHub',
            'icon' => 'lucide:github',
            'tagline' => 'Existing project',
            'description' => 'Bring an existing Drupal repository. Lifna clones it and runs composer install.',
            'highlights' => ['Deploys when you push', 'Production and test branches', 'Private repositories supported'],
        ],
    ];
    $selectedStarter =
        old('starter') ?: (old('type') === 'github' || request()->query('starter') === 'github' ? 'github' : old('drupal_package', 'drupal/cms'));
    $selectedStarter = array_key_exists($selectedStarter, $choices) ? $selectedStarter : 'drupal/cms';
    $selectedGithubRepository = old('github_repository');
    $selectedPhp = old('php_version', config('lifna.default_php_version'));
    $readyForDetails = $selectedStarter !== 'github' || ($githubConnected && filled($selectedGithubRepository));
    $podsEnabled = $podsEnabled ?? false;
    $dedicatedServers = $dedicatedServers ?? collect();
    $dedicatedFromPence = $dedicatedFromPence ?? null;
    $sharedRefusal = $sharedRefusals[$selectedStarter === 'github' ? 'github' : 'new'] ?? null;
    $selectedHosting = old('hosting', (request()->query('hosting') === 'dedicated' || $sharedRefusal) && $podsEnabled ? 'dedicated' : 'shared');
    $readyServers = $dedicatedServers->filter(fn($server) => $server->canHostNewSites());
    $requestedServer = $readyServers->firstWhere('id', (int) request()->query('server'));
    $selectedServer = (int) old('server_id', $requestedServer?->id ?? ($readyServers->count() === 1 ? $readyServers->first()->id : 0));
    $sharedPrice = '£' . number_format(config('lifna.base_price_pence') / 100, 0);
    $inputClass = 'block w-full rounded-lg border-line-control text-sm shadow-sm focus:border-accent focus:ring-accent';
@endphp

<x-app-layout title="Create a new site">
    <x-page-header title="Create a new site" subtitle="Pick a starting point, name it, and Lifna has it running in about a minute." :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'New site']]">
        <x-slot:actions>
            <x-button variant="secondary" icon="lucide:arrow-right-left" :href="route('sites.migrate')">Already have a Drupal site?</x-button>
        </x-slot:actions>
    </x-page-header>

    <form method="POST" action="{{ route('sites.store') }}" class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr),340px]" data-create-site-form>
        @csrf

        <div class="min-w-0 space-y-5">
            @if ($isFirstSite)
                <div class="flex items-start gap-3 rounded-xl border border-accent-line bg-accent-soft/70 px-5 py-4">
                    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-accent-solid text-accent-on">
                        <iconify-icon class="text-lg" icon="lucide:wand-sparkles"></iconify-icon>
                    </span>
                    <div class="text-sm">
                        <p class="font-semibold text-fg">Quick start picked for you</p>
                        <p class="mt-0.5 text-fg-muted">We've selected <strong class="font-semibold text-fg">Drupal CMS</strong> on a free
                            <code class="rounded bg-surface px-1 text-xs">.{{ config('lifna.domain') }}</code> URL. Give it a name and create it. You can add a
                            custom domain later.
                        </p>
                    </div>
                </div>
            @endif

            <x-card title="Choose a starting point" subtitle="Start fresh from a Drupal starter, or bring a repository you already have.">
                <fieldset>
                    <legend class="sr-only">Starting point</legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($choices as $value => $choice)
                            <label class="relative block cursor-pointer" data-starter-option="{{ $value }}">
                                <input type="radio" name="starter" value="{{ $value }}" class="peer sr-only" @checked($selectedStarter === $value)>
                                <span
                                    class="flex h-full items-start gap-3 rounded-xl border border-line bg-surface p-4 transition-colors hover:border-accent-line peer-checked:border-accent peer-checked:bg-accent-soft/60 peer-checked:ring-1 peer-checked:ring-accent peer-focus-visible:ring-2 peer-focus-visible:ring-accent/40">
                                    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg">
                                        <iconify-icon class="text-lg" icon="{{ $choice['icon'] }}"></iconify-icon>
                                    </span>
                                    <span class="min-w-0 flex-1 pr-5">
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm font-semibold text-fg">{{ $choice['label'] }}</span>
                                            <x-badge class="!px-2 !py-0.5" :tone="$loop->first ? 'purple' : 'neutral'">{{ $choice['tagline'] }}</x-badge>
                                        </span>
                                        <span class="mt-1 block text-xs leading-relaxed text-fg-muted">{{ $choice['description'] }}</span>
                                    </span>
                                </span>
                                <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-accent-fg peer-checked:block"
                                    icon="lucide:circle-check"></iconify-icon>
                            </label>
                        @endforeach
                    </div>
                    @error('starter')
                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                    @error('drupal_package')
                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </fieldset>
            </x-card>

            <div id="github-import-step" class="{{ $selectedStarter === 'github' ? '' : 'hidden' }}">
                <x-card title="GitHub repository" subtitle="Choose the repository Lifna should import.">
                    @if ($githubConnected)
                        <label for="github_repository_search" class="mb-1 block text-sm font-medium text-fg-muted">Repository</label>
                        <div data-repo-picker>
                            {{-- The icon is centred on this wrapper, so it must hold only the input, not the list below it. --}}
                            <div class="relative">
                                <iconify-icon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-fg-subtle"
                                    icon="lucide:search"></iconify-icon>
                                <input type="text" id="github_repository_search" role="combobox" aria-expanded="false" aria-controls="github_repository_list"
                                    aria-autocomplete="list" autocomplete="off" placeholder="Search your repositories" value="{{ $selectedGithubRepository }}"
                                    class="{{ $inputClass }} pl-9">
                            </div>
                            <ul id="github_repository_list" role="listbox"
                                class="mt-1 hidden max-h-72 w-full overflow-auto rounded-lg border border-line bg-surface py-1 text-sm shadow-sm">
                                @foreach ($githubRepositories as $repo)
                                    <li role="option" id="github-repo-{{ $loop->index }}" data-value="{{ $repo['full_name'] }}" aria-selected="false"
                                        class="flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-fg-muted hover:bg-accent-soft aria-selected:bg-accent-soft aria-selected:text-accent-fg">
                                        <span class="truncate">{{ $repo['full_name'] }}</span>
                                        @if ($repo['private'])
                                            <span class="flex-shrink-0 text-xs text-fg-subtle">Private</span>
                                        @endif
                                    </li>
                                @endforeach
                                <li class="hidden px-3 py-2 text-fg-muted" data-repo-empty>No repositories match.</li>
                            </ul>
                        </div>
                        {{-- The select stays the form field so a choice submits and fills the branch as before. --}}
                        <select id="github_repository" name="github_repository" class="sr-only" tabindex="-1" aria-hidden="true">
                            <option value="">Choose a repository</option>
                            @foreach ($githubRepositories as $repo)
                                <option value="{{ $repo['full_name'] }}" data-default-branch="{{ $repo['default_branch'] }}" @selected($selectedGithubRepository === $repo['full_name'])>
                                    {{ $repo['full_name'] }}{{ $repo['private'] ? ' · private' : '' }}
                                </option>
                            @endforeach
                        </select>
                        @error('github_repository')
                            <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                        @enderror
                        @if ($githubError)
                            <p class="mt-1 text-xs text-warning-fg">{{ $githubError }}</p>
                        @elseif (empty($githubRepositories))
                            <p class="mt-1 text-xs text-fg-muted">No repositories were returned by GitHub.</p>
                        @elseif (!$githubInstallUrl)
                            <p class="mt-1 text-xs text-fg-muted">Private repositories use your encrypted GitHub connection.</p>
                        @endif
                        @if ($githubInstallUrl)
                            <p class="mt-1 text-xs text-fg-muted">
                                Lifna only gets access to the repositories you install its GitHub App on.
                                <a href="{{ $githubInstallUrl }}" class="font-medium text-fg underline">Install it on a repository</a>
                                then come back and choose it here.
                            </p>
                        @endif
                    @else
                        <div class="flex flex-col gap-3 rounded-xl border border-line bg-subtle px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="text-sm text-fg-muted">
                                <p class="font-semibold text-fg">Connect GitHub to choose a repository</p>
                                <p class="mt-0.5 text-xs">You will come back here before entering the site name.</p>
                            </div>
                            @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
                                <x-button :href="route('github.connect', ['return_to' => 'sites.create'])" variant="secondary" icon="lucide:github" class="whitespace-nowrap">
                                    Connect GitHub
                                </x-button>
                            @else
                                <span class="text-xs font-medium text-warning-fg">GitHub is not configured.</span>
                            @endif
                        </div>
                    @endif
                </x-card>
            </div>

            <div data-site-details class="{{ $readyForDetails ? '' : 'hidden' }}">
                <x-card title="Site details">
                    <div class="space-y-5">
                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <label for="name" class="mb-1 block text-sm font-medium text-fg-muted">Site name</label>
                                <input id="name" name="name" type="text" required placeholder="My Drupal Site" value="{{ old('name') }}"
                                    data-slug-source="name" autocomplete="off" class="{{ $inputClass }}">
                                @error('name')
                                    <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label for="slug" class="mb-1 block text-sm font-medium text-fg-muted">
                                    Site URL <span class="text-xs font-normal text-fg-subtle">(from the site name)</span>
                                </label>
                                <div class="flex rounded-lg shadow-sm">
                                    <input id="slug" name="slug" type="text" required readonly value="{{ old('slug') }}"
                                        data-slug-target="slug" pattern="[a-z0-9\-]+" placeholder="my-drupal-site"
                                        class="min-w-0 flex-1 cursor-not-allowed rounded-l-lg rounded-r-none border-line-control bg-subtle font-mono text-sm text-fg-muted shadow-sm">
                                    <span
                                        class="inline-flex items-center rounded-r-lg border border-l-0 border-line-control bg-subtle px-3 text-sm text-fg-muted">.{{ config('lifna.domain') }}</span>
                                </div>
                                @error('slug')
                                    <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <div id="import-fields" class="grid gap-4 md:grid-cols-2 {{ $selectedStarter === 'github' ? '' : 'hidden' }}">
                            <div>
                                <label for="git_default_branch" class="mb-1 block text-sm font-medium text-fg-muted">Production branch</label>
                                <input id="git_default_branch" name="git_default_branch" type="text" placeholder="main"
                                    value="{{ old('git_default_branch', 'main') }}" class="{{ $inputClass }} font-mono">
                            </div>
                            <div>
                                <label for="git_develop_branch" class="mb-1 block text-sm font-medium text-fg-muted">Test branch</label>
                                <input id="git_develop_branch" name="git_develop_branch" type="text" placeholder="develop"
                                    value="{{ old('git_develop_branch', 'develop') }}" class="{{ $inputClass }} font-mono">
                            </div>
                        </div>

                        <fieldset class="border-t border-line pt-5">
                            <legend class="sr-only">PHP version</legend>
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm font-medium text-fg-muted">PHP version</p>
                                    <p class="mt-0.5 text-xs text-fg-muted">You can change this later in site settings.</p>
                                </div>
                                <div class="inline-flex rounded-lg border border-line bg-subtle p-1">
                                    @foreach ($phpVersions as $version)
                                        <label class="cursor-pointer">
                                            <input type="radio" name="php_version" value="{{ $version }}" class="peer sr-only"
                                                @checked($selectedPhp === $version)>
                                            <span
                                                class="block rounded-md px-4 py-1.5 text-sm font-medium text-fg-muted transition-colors hover:text-fg peer-checked:bg-surface peer-checked:text-accent-fg peer-checked:shadow-sm peer-focus-visible:ring-2 peer-focus-visible:ring-accent/40">PHP
                                                {{ $version }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </fieldset>
                    </div>
                </x-card>
            </div>

            <x-card title="Where it runs" subtitle="Start on shared hosting and move to a server of your own whenever you need more room.">
                <fieldset>
                    <legend class="sr-only">Hosting</legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ([
        'shared' => ['Shared hosting', 'lucide:layers', $sharedPrice . ' / month per site', 'Runs on Lifna\'s managed servers alongside other sites. Right for most sites, and free while you build.', true],
        'dedicated' => ['Dedicated server', 'lucide:server', $dedicatedFromPence ? 'Servers from £' . number_format($dedicatedFromPence / 100, 2) . ' / month' : 'Your own server', 'A server that runs only your sites, at the provider and in the region you pick. One monthly price covers the server, daily backups and Lifna looking after it.', $podsEnabled],
    ] as $value => [$label, $icon, $price, $description, $enabled])
                            <label class="relative block cursor-pointer" data-hosting-option="{{ $value }}">
                                <input type="radio" name="hosting" value="{{ $value }}" class="peer sr-only" @checked($selectedHosting === $value)
                                    @disabled(!$enabled || ($value === 'shared' && $sharedRefusal))>
                                <span
                                    class="flex h-full items-start gap-3 rounded-xl border border-line bg-surface p-4 transition-colors hover:border-accent-line peer-checked:border-accent peer-checked:bg-accent-soft/60 peer-checked:ring-1 peer-checked:ring-accent peer-focus-visible:ring-2 peer-focus-visible:ring-accent/40 peer-disabled:cursor-not-allowed peer-disabled:opacity-60">
                                    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg">
                                        <iconify-icon class="text-lg" icon="{{ $icon }}"></iconify-icon>
                                    </span>
                                    <span class="min-w-0 flex-1 pr-5">
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm font-semibold text-fg">{{ $label }}</span>
                                            @if (!$enabled)
                                                <x-badge class="!px-2 !py-0.5">Coming soon</x-badge>
                                            @endif
                                        </span>
                                        <span class="mt-0.5 block text-sm font-medium text-accent-fg">{{ $price }}</span>
                                        <span class="mt-1 block text-xs leading-relaxed text-fg-muted">{{ $description }}</span>
                                        @if ($value === 'shared')
                                            <span
                                                class="{{ $sharedRefusal ? '' : 'hidden' }} mt-2 flex items-start gap-1.5 text-xs font-medium text-warning-fg"
                                                data-shared-refusal>
                                                <iconify-icon class="mt-px flex-shrink-0" icon="lucide:info"></iconify-icon>
                                                <span data-shared-refusal-text>{{ $sharedRefusal }}</span>
                                            </span>
                                        @endif
                                    </span>
                                </span>
                                <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-accent-fg peer-checked:block"
                                    icon="lucide:circle-check"></iconify-icon>
                            </label>
                        @endforeach
                    </div>
                    @error('hosting')
                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </fieldset>

                <div class="mt-5 border-t border-line pt-5 {{ $selectedHosting === 'dedicated' ? '' : 'hidden' }}" data-dedicated-step>
                    @if ($dedicatedServers->isNotEmpty())
                        <fieldset>
                            <legend class="mb-2 text-sm font-medium text-fg-muted">Choose a server</legend>
                            <div class="divide-y divide-line overflow-hidden rounded-xl border border-line">
                                @foreach ($dedicatedServers as $server)
                                    @php($ready = $server->canHostNewSites())
                                    <label
                                        class="flex cursor-pointer items-center gap-3 px-4 py-3 transition-colors hover:bg-subtle has-[:checked]:bg-accent-soft/60 has-[:disabled]:cursor-not-allowed has-[:disabled]:hover:bg-surface"
                                        data-server-option="{{ $server->slug }}">
                                        @php($githubReady = in_array($server->id, $githubReadyServerIds, true))
                                        <input type="radio" name="server_id" value="{{ $server->id }}"
                                            class="h-4 w-4 border-line-control text-accent-fg focus:ring-accent" @checked($selectedServer === $server->id)
                                            data-ready="{{ $ready ? '1' : '0' }}" data-github-ready="{{ $githubReady ? '1' : '0' }}"
                                            @disabled(!$ready || ($selectedStarter === 'github' && !$githubReady))>
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-semibold {{ $ready ? 'text-fg' : 'text-fg-muted' }}">{{ $server->name }}</span>
                                            <span class="block text-xs text-fg-muted">
                                                {{ $server->provider === 'manual' ? 'Connected by you' : 'Run by Lifna on ' . $server->providerLabel() }}
                                                @if ($server->provider_server_type)
                                                    · <span class="font-mono">{{ $server->provider_server_type }}</span>
                                                @endif
                                                @if ($server->provider_location)
                                                    · {{ $server->provider_location }}
                                                @endif
                                                ·
                                                {{ trans_choice('{0} no sites yet|{1} 1 environment|[2,*] :count environments', $server->environments_count) }}
                                            </span>
                                            @unless ($ready)
                                                <span class="block text-xs font-medium text-warning-fg" data-server-blocker>{{ $server->newSiteBlocker() }}</span>
                                            @endunless
                                            @if ($ready && !$githubReady)
                                                <span class="{{ $selectedStarter === 'github' ? '' : 'hidden' }} block text-xs font-medium text-warning-fg"
                                                    data-github-unready>Needs a Pod agent update before it can host sites from GitHub.</span>
                                            @endif
                                        </span>
                                        <x-badge :tone="$server->isAwaitingApproval() ? 'purple' : $server->statusTone()">{{ $server->isAwaitingApproval() ? 'Order received' : $server->statusLabel() }}</x-badge>
                                    </label>
                                @endforeach
                            </div>
                            @error('server_id')
                                <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                            @enderror
                        </fieldset>
                        <p class="mt-3 text-sm">
                            <span class="text-fg-muted">Need another?</span>
                            <a href="{{ route('servers.create', ['return_to' => 'sites.create']) }}" data-save-site-draft
                                class="font-medium text-accent-fg hover:text-accent-fg">Order a
                                server</a>
                        </p>
                    @else
                        <a href="{{ $podsEnabled ? route('servers.create', ['return_to' => 'sites.create']) : '#' }}" data-save-site-draft
                            class="flex items-center gap-4 rounded-xl border border-dashed border-line-control p-4 transition-colors hover:border-accent hover:bg-accent-soft/40">
                            <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg">
                                <iconify-icon class="text-xl" icon="lucide:server-cog"></iconify-icon>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-semibold text-fg">Order a dedicated server</span>
                                <span class="mt-0.5 block text-xs leading-relaxed text-fg-muted">Pick a provider, region and size. Once it's running, come
                                    back and
                                    choose it here.</span>
                            </span>
                            <iconify-icon class="text-lg text-fg-subtle" icon="lucide:arrow-right"></iconify-icon>
                        </a>
                        @error('server_id')
                            <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                        @enderror
                    @endif
                </div>
            </x-card>
        </div>

        <aside class="min-w-0 space-y-5 lg:sticky lg:top-6">
            <x-card title="Summary">
                @foreach ($choices as $value => $choice)
                    <div data-starter-summary="{{ $value }}" class="{{ $selectedStarter === $value ? '' : 'hidden' }}">
                        <div class="flex items-center gap-3">
                            <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg">
                                <iconify-icon class="text-lg" icon="{{ $choice['icon'] }}"></iconify-icon>
                            </span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-fg">{{ $choice['label'] }}</p>
                                <p class="text-xs text-fg-muted">{{ $choice['tagline'] }}</p>
                            </div>
                        </div>
                        <ul class="mt-4 space-y-1.5 text-sm text-fg-muted">
                            @foreach ($choice['highlights'] as $highlight)
                                <li class="flex items-start gap-2">
                                    <iconify-icon class="mt-0.5 flex-shrink-0 text-success-fg" icon="lucide:check"></iconify-icon>
                                    {{ $highlight }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach

                <dl class="mt-4 space-y-2 border-t border-line pt-4 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-fg-muted">URL</dt>
                        <dd class="min-w-0 truncate font-mono text-xs text-fg" data-summary-url>
                            {{ old('slug') ?: 'your-site' }}.{{ config('lifna.domain') }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-fg-muted">Hosting</dt>
                        <dd class="min-w-0 truncate text-right text-fg" data-summary-hosting>Shared</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-fg-muted">Runtime</dt>
                        <dd class="text-fg" data-summary-php>PHP {{ $selectedPhp }}</dd>
                    </div>
                </dl>

                <p class="mt-4 flex items-start gap-2 rounded-lg bg-subtle px-3 py-2 text-xs text-fg-muted" data-summary-next>
                    <iconify-icon class="mt-px flex-shrink-0 text-sm text-fg-subtle" icon="lucide:info"></iconify-icon>
                    <span data-next-new class="{{ $selectedStarter === 'github' ? 'hidden' : '' }}">After provisioning you'll finish setup in the Drupal
                        installer, where you choose
                        the admin account and any optional recipes.</span>
                    <span data-next-github class="{{ $selectedStarter === 'github' ? '' : 'hidden' }}">After cloning, install Drupal in the browser or import
                        a database from your
                        current host.</span>
                </p>

                <div class="mt-5 space-y-2 {{ $readyForDetails ? '' : 'hidden' }}" data-create-ready-only>
                    <x-button variant="primary" iconRight="lucide:arrow-right" class="w-full justify-center">Create site</x-button>
                    <x-button :href="route('dashboard')" variant="ghost" class="w-full justify-center">Cancel</x-button>
                </div>
            </x-card>

            <div class="rounded-xl border border-accent-line bg-accent-soft/60 px-5 py-4">
                <p class="text-sm font-semibold text-fg">Included free during development</p>
                <ul class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs text-fg-muted">
                    @foreach (['Lifna preview URL', 'Git-managed code', 'Deploy pipeline', config('lifna.free_trial_days') . '-day free trial', 'Backups', 'Security updates'] as $perk)
                        <li class="flex items-center gap-1.5">
                            <iconify-icon class="flex-shrink-0 text-success-fg" icon="lucide:check-circle-2"></iconify-icon> {{ $perk }}
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-fg-muted" data-price-shared>{{ $sharedPrice }}/month when you add a custom domain and go live.</p>
                <p class="mt-3 hidden text-xs text-fg-muted" data-price-dedicated>Runs on your dedicated server, with no per-site charge. The server price
                    covers it.</p>
            </div>
        </aside>
    </form>

    <script>
        (function() {
            const domain = @json(config('lifna.domain'));
            const slugifySiteName = s => s.toString().toLowerCase().trim()
                .replace(/[^a-z0-9\s-]/g, '').replace(/\s+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 63);
            const name = document.getElementById('name');
            const slug = document.getElementById('slug');
            const repo = document.getElementById('github_repository');
            const branch = document.getElementById('git_default_branch');
            const toggle = (el, hidden) => el?.classList.toggle('hidden', hidden);

            function syncSummary() {
                document.querySelector('[data-summary-url]').textContent = (slug.value || 'your-site') + '.' + domain;
                const php = document.querySelector('input[name="php_version"]:checked');
                document.querySelector('[data-summary-php]').textContent = php ? 'PHP ' + php.value : '';
            }

            function syncHosting() {
                const dedicated = document.querySelector('input[name="hosting"]:checked')?.value === 'dedicated';
                const server = document.querySelector('input[name="server_id"]:checked');
                toggle(document.querySelector('[data-dedicated-step]'), !dedicated);
                toggle(document.querySelector('[data-price-shared]'), dedicated);
                toggle(document.querySelector('[data-price-dedicated]'), !dedicated);
                document.querySelector('[data-summary-hosting]').textContent = !dedicated ? 'Shared' :
                    (server ? server.closest('label').querySelector('.font-semibold').textContent.trim() : 'Choose a server');
            }

            const sharedRefusals = @json($sharedRefusals);

            // Shared hosting or a server may take starters but not git sites (or nothing yet), so
            // the hosting choices follow the starting point instead of the starter being blocked.
            function syncHostingForStarter(isGithub) {
                const refusal = sharedRefusals[isGithub ? 'github' : 'new'];
                const shared = document.querySelector('input[name="hosting"][value="shared"]');
                const dedicated = document.querySelector('input[name="hosting"][value="dedicated"]');
                if (shared) {
                    shared.disabled = Boolean(refusal);
                    toggle(document.querySelector('[data-shared-refusal]'), !refusal);
                    document.querySelector('[data-shared-refusal-text]').textContent = refusal || '';
                    if (refusal && shared.checked && dedicated && !dedicated.disabled) dedicated.checked = true;
                }
                document.querySelectorAll('input[name="server_id"]').forEach(input => {
                    input.disabled = input.dataset.ready !== '1' || (isGithub && input.dataset.githubReady !== '1');
                    if (input.disabled) input.checked = false;
                });
                document.querySelectorAll('[data-github-unready]').forEach(el => toggle(el, !isGithub));
                syncHosting();
            }

            function syncStarterUI() {
                const starter = document.querySelector('input[name="starter"]:checked')?.value || 'drupal/cms';
                const isGithub = starter === 'github';
                syncHostingForStarter(isGithub);
                const readyForDetails = !isGithub || Boolean(repo && repo.value);

                toggle(document.getElementById('github-import-step'), !isGithub);
                toggle(document.getElementById('import-fields'), !isGithub);
                toggle(document.querySelector('[data-site-details]'), !readyForDetails);
                document.querySelectorAll('[data-create-ready-only]').forEach(el => toggle(el, !readyForDetails));
                document.querySelectorAll('[data-starter-summary]').forEach(el => toggle(el, el.dataset.starterSummary !== starter));
                toggle(document.querySelector('[data-next-new]'), isGithub);
                toggle(document.querySelector('[data-next-github]'), !isGithub);
            }

            // Ordering a server leaves this page, so keep what was typed and put it back on return.
            const draftKey = 'lifna.newSiteDraft';
            document.querySelectorAll('[data-save-site-draft]').forEach(link => link.addEventListener('click', () => {
                sessionStorage.setItem(draftKey, JSON.stringify({
                    name: name?.value || '',
                    starter: document.querySelector('input[name="starter"]:checked')?.value || '',
                    php: document.querySelector('input[name="php_version"]:checked')?.value || '',
                }));
            }));
            const draft = JSON.parse(sessionStorage.getItem(draftKey) || 'null');
            sessionStorage.removeItem(draftKey);
            if (draft && name && !name.value) {
                name.value = draft.name;
                slug.value = slugifySiteName(draft.name);
                const pick = (field, value) => {
                    const input = value && document.querySelector(`input[name="${field}"][value="${CSS.escape(value)}"]`);
                    if (input && !input.disabled) input.checked = true;
                };
                pick('starter', draft.starter);
                pick('php_version', draft.php);
                pick('hosting', 'dedicated');
                syncStarterUI();
                syncSummary();
            }

            document.querySelectorAll('input[name="starter"]').forEach(r => r.addEventListener('change', syncStarterUI));
            document.querySelectorAll('input[name="php_version"]').forEach(r => r.addEventListener('change', syncSummary));
            document.querySelectorAll('input[name="hosting"], input[name="server_id"]').forEach(r => r.addEventListener('change', syncHosting));
            name?.addEventListener('input', () => {
                slug.value = slugifySiteName(name.value);
                syncSummary();
            });

            repo?.addEventListener('change', () => {
                const selected = repo.options[repo.selectedIndex];
                if (repo.value && selected) {
                    if (branch && selected.dataset.defaultBranch) branch.value = selected.dataset.defaultBranch;
                    if (name && !name.value) {
                        name.value = repo.value.split('/').pop().replace(/[-_]+/g, ' ');
                        slug.value = slugifySiteName(name.value);
                    }
                }
                syncStarterUI();
                syncSummary();
            });

            const repoSearch = document.getElementById('github_repository_search');
            const repoList = document.getElementById('github_repository_list');
            if (repo && repoSearch && repoList) {
                const options = [...repoList.querySelectorAll('[role="option"]')];
                const empty = repoList.querySelector('[data-repo-empty]');
                let active = -1;
                const visible = () => options.filter(o => !o.classList.contains('hidden'));
                const open = show => {
                    toggle(repoList, !show);
                    repoSearch.setAttribute('aria-expanded', show ? 'true' : 'false');
                };
                const highlight = index => {
                    const shown = visible();
                    options.forEach(o => o.setAttribute('aria-selected', 'false'));
                    active = shown.length ? (index + shown.length) % shown.length : -1;
                    if (active >= 0) {
                        shown[active].setAttribute('aria-selected', 'true');
                        shown[active].scrollIntoView({
                            block: 'nearest'
                        });
                        repoSearch.setAttribute('aria-activedescendant', shown[active].id);
                    } else {
                        repoSearch.removeAttribute('aria-activedescendant');
                    }
                };
                const filter = () => {
                    const terms = repoSearch.value.toLowerCase().split(/\s+/).filter(Boolean);
                    options.forEach(o => toggle(o, !terms.every(t => o.dataset.value.toLowerCase().includes(t))));
                    toggle(empty, visible().length > 0);
                    highlight(0);
                };
                const choose = option => {
                    repoSearch.value = option.dataset.value;
                    repo.value = option.dataset.value;
                    repo.dispatchEvent(new Event('change'));
                    open(false);
                };
                repoSearch.addEventListener('focus', () => {
                    repoSearch.select();
                    options.forEach(o => toggle(o, false));
                    toggle(empty, options.length > 0);
                    open(true);
                    highlight(Math.max(0, options.findIndex(o => o.dataset.value === repo.value)));
                });
                repoSearch.addEventListener('input', () => {
                    open(true);
                    filter();
                });
                repoSearch.addEventListener('keydown', e => {
                    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                        e.preventDefault();
                        open(true);
                        highlight(active + (e.key === 'ArrowDown' ? 1 : -1));
                    } else if (e.key === 'Enter' && repoList.classList.contains('hidden') === false) {
                        e.preventDefault();
                        const option = visible()[active];
                        if (option) choose(option);
                    } else if (e.key === 'Escape') {
                        open(false);
                    }
                });
                repoList.addEventListener('mousedown', e => {
                    const option = e.target.closest('[role="option"]');
                    if (option) {
                        e.preventDefault();
                        choose(option);
                    }
                });
                // Leaving the box without picking shows the current choice again.
                repoSearch.addEventListener('blur', () => {
                    open(false);
                    repoSearch.value = repo.value;
                });
            }

            if (repo?.value) repo.dispatchEvent(new Event('change'));
            syncStarterUI();
            syncSummary();
            syncHosting();
        })();
    </script>
</x-app-layout>
