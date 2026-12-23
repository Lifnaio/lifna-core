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
    // Lifna Cloud has no pooled hosting for new sites; an install that runs sites on its own Docker host still offers it.
    $pooledOffered = $pooledOffered ?? true;
    $dedicatedServers = $dedicatedServers ?? collect();
    $dedicatedFromPence = $dedicatedFromPence ?? null;
    $sharedRefusal = $sharedRefusals[$selectedStarter === 'github' ? 'github' : 'new'] ?? null;
    $selectedHosting = !$pooledOffered
        ? 'dedicated'
        : old('hosting', (request()->query('hosting') === 'dedicated' || $sharedRefusal) && $podsEnabled ? 'dedicated' : 'shared');
    $readyServers = $dedicatedServers->filter(fn($server) => $server->canHostNewSites());
    $requestedServer = $readyServers->firstWhere('id', (int) request()->query('server'));
    // Without pooled hosting a server is always needed, so the least busy ready one is picked for you.
    $recommendedServer = $pooledOffered ? ($readyServers->count() === 1 ? $readyServers->first() : null) : $readyServers->sortBy('environments_count')->first();
    $selectedServer = (int) old('server_id', $requestedServer?->id ?? ($recommendedServer?->id ?? 0));
    $sharedPrice = '£' . number_format(config('lifna.base_price_pence') / 100, 0);
    $sharedHostingText = 'Shared hosting. Free while you build, ' . $sharedPrice . ' a month once you add a custom domain and go live.';
    $openDefaults =
        ($pooledOffered && ($selectedHosting === 'dedicated' || $sharedRefusal)) ||
        $errors->hasAny(['hosting', 'server_id', 'php_version', 'git_default_branch', 'git_develop_branch']);
    $selectedServerName = $dedicatedServers->firstWhere('id', $selectedServer)?->name;
    // The first part still missing something. The script below keeps it in step as the form is filled in.
    $formStep = match (true) {
        !$readyForDetails => 0,
        $selectedHosting === 'dedicated' && $selectedServerName === null => 1,
        default => 2,
    };
@endphp

<x-app-layout title="New site">
    <x-lifna::page-header title="New site" subtitle="Pick a starting point and a name. Everything else has a sensible default you can change later."
        :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'New site']]" />

    <div class="max-w-3xl">
        @foreach ([0, 1, 2] as $step)
            <div data-form-step="{{ $step }}" @if ($formStep !== $step) hidden @endif>
                @include('sites.partials.new-site-steps', ['current' => $step])
            </div>
        @endforeach

        @if ($changesPaused ?? null)
            <x-lifna::alert tone="danger" class="mb-6" title="New sites are paused" data-changes-paused>{{ $changesPaused }}
                <x-slot:actions><x-lifna::button size="sm" :href="route('workspace.overview')">Go to billing</x-lifna::button></x-slot:actions>
            </x-lifna::alert>
        @endif

        <form method="POST" action="{{ route('sites.store') }}" class="min-w-0 space-y-6" data-create-site-form>

            @if ($isFirstSite)
                <x-lifna::alert tone="info" title="Quick start picked for you">
                    {{ 'We have selected Drupal CMS on a free .' . config('lifna.domain') . ' address. Give it a name and create it. You can add a custom domain later.' }}
                </x-lifna::alert>
            @endif

            <x-lifna::card title="Starting point" :level="2">
                <fieldset>
                    <legend class="sr-only">Starting point</legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($choices as $value => $choice)
                            <div class="rounded-card border border-line p-3 has-[:checked]:border-fg" data-starter-option="{{ $value }}">
                                <x-lifna::radio name="starter" :value="$value" :id="'starter-' . $loop->index" :label="$choice['label']" :description="($loop->first ? 'Recommended. ' : '') . $choice['description']" :checked="$selectedStarter === $value" />
                            </div>
                        @endforeach
                    </div>
                    @error('starter')
                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                    @error('drupal_package')
                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </fieldset>
                <p class="mt-4 text-sm text-fg-muted">Already running Drupal somewhere else? <x-lifna::link :href="route('sites.migrate')">Migrate it
                        instead</x-lifna::link></p>
            </x-lifna::card>

            <div id="github-import-step" class="{{ $selectedStarter === 'github' ? '' : 'hidden' }}">
                <x-lifna::card title="GitHub repository" subtitle="Choose the repository Lifna should import." :level="2">
                    @if ($githubConnected)
                        <x-lifna::label for="github_repository_search">Repository</x-lifna::label>
                        <div data-repo-picker>
                            {{-- The icon is centred on this wrapper, so it must hold only the input, not the list below it. --}}
                            <div class="relative">
                                <iconify-icon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-fg-subtle" icon="lucide:search"
                                    aria-hidden="true"></iconify-icon>
                                <x-lifna::input type="text" id="github_repository_search" role="combobox" aria-expanded="false"
                                    aria-controls="github_repository_list" aria-autocomplete="list" autocomplete="off" placeholder="Search your repositories"
                                    value="{{ $selectedGithubRepository }}" class="pl-9" />
                            </div>
                            <ul id="github_repository_list" role="listbox"
                                class="mt-1 hidden max-h-72 w-full overflow-auto rounded-control border border-line bg-surface py-1 text-sm shadow-surface">
                                @foreach ($githubRepositories as $repo)
                                    <li role="option" id="github-repo-{{ $loop->index }}" data-value="{{ $repo['full_name'] }}" aria-selected="false"
                                        class="flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-fg-muted hover:bg-subtle aria-selected:bg-subtle aria-selected:text-fg">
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
                                <x-lifna::link :href="$githubInstallUrl">Install it on a repository</x-lifna::link>
                                then come back and choose it here.
                            </p>
                        @endif
                    @else
                        <div class="flex flex-col gap-3 rounded-card border border-line bg-subtle px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="text-sm text-fg-muted">
                                <p class="font-medium text-fg">Connect GitHub to choose a repository</p>
                                <p class="mt-0.5 text-xs">You will come back here before entering the site name.</p>
                            </div>
                            @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
                                <x-lifna::button :href="route('github.connect', ['return_to' => 'sites.create'])" variant="secondary"><x-lifna::brand-logo brand="github" size="sm"
                                        class="-ml-0.5" />Connect GitHub</x-lifna::button>
                            @else
                                <span class="text-xs font-medium text-warning-fg">GitHub is not configured.</span>
                            @endif
                        </div>
                    @endif
                </x-lifna::card>
            </div>

            <div data-site-details class="space-y-6 {{ $readyForDetails ? '' : 'hidden' }}">
                @unless ($pooledOffered)
                    <x-lifna::card title="Where it runs" :level="2" data-where-it-runs
                        subtitle="Every site runs on a server of yours. Several sites can share one. Its cost is separate from your Lifna plan.">
                        <input type="radio" name="hosting" value="dedicated" checked class="sr-only" tabindex="-1" aria-hidden="true">
                        @include('sites.partials.create-server-picker')
                    </x-lifna::card>
                @endunless

                <x-lifna::card title="Name" :level="2">
                    <x-lifna::label for="name">Site name</x-lifna::label>
                    <x-lifna::input id="name" name="name" required placeholder="Riverside Bakery" :value="old('name')" data-slug-source="name"
                        autocomplete="off" aria-describedby="name-address" :error="$errors->get('name') ?: $errors->get('slug')" />
                    <input id="slug" name="slug" type="hidden" value="{{ old('slug') }}" data-slug-target="slug">
                    <p id="name-address" class="mt-1.5 text-xs text-fg-muted">Your site will be at <span class="font-mono text-fg"
                            data-summary-url>{{ (old('slug') ?: 'your-site') . '.' . config('lifna.domain') }}</span>. You can connect your own domain when you
                        are ready.</p>
                </x-lifna::card>

                <x-lifna::card :title="$pooledOffered ? 'Defaults we will use' : 'Review and costs'" :subtitle="$pooledOffered
                    ? 'Nothing here needs a decision to get started.'
                    : 'What will be created and what it costs. The server is billed separately from the Lifna plan.'" :level="2">
                    <dl class="divide-y divide-line text-sm">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5">
                            <dt class="font-medium text-fg">Hosting</dt>
                            <dd class="text-fg-muted sm:text-right" data-summary-hosting>
                                {{ $selectedHosting === 'dedicated' ? 'Your server: ' . ($selectedServerName ?? 'choose one above') : $sharedHostingText }}
                            </dd>
                        </div>
                        @unless ($pooledOffered)
                            <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5" data-summary-plan>
                                <dt class="font-medium text-fg">Lifna plan</dt>
                                <dd class="text-fg-muted sm:text-right">
                                    {{ $planIncludesSites ?? false ? 'Included. Another website adds nothing to your plan.' : (($startingPrice = app(\App\Services\Billing\PlanCatalogue::class)->startingPrice()) ? "No charge yet. Workspace plans start at {$startingPrice} a month." : 'No charge yet. Workspace plan prices are still being confirmed.') }}
                                </dd>
                            </div>
                        @endunless
                        <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5 {{ $selectedStarter === 'github' ? '' : 'hidden' }}"
                            data-summary-repository-row>
                            <dt class="font-medium text-fg">Repository</dt>
                            <dd class="font-mono text-xs text-fg-muted" data-summary-repository>{{ $selectedGithubRepository }}</dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5">
                            <dt class="font-medium text-fg">PHP</dt>
                            <dd class="text-fg-muted" data-summary-php>{{ $selectedPhp }}</dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5">
                            <dt class="font-medium text-fg">Branches</dt>
                            <dd class="text-fg-muted" data-summary-branches>
                                {{ old('git_default_branch', 'main') . ' for Production, ' . old('git_develop_branch', 'develop') . ' for Test' }}</dd>
                        </div>
                    </dl>
                    <details class="mt-3" data-change-defaults @if ($openDefaults) open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-fg underline-offset-4 hover:underline">
                            {{ $pooledOffered ? 'Change hosting, PHP or branches' : 'Change PHP or branches' }}
                        </summary>
                        <div class="mt-4 space-y-5">
                            @if ($pooledOffered)
                                <fieldset>
                                    <legend class="mb-1 text-sm font-medium text-fg">Hosting</legend>
                                    <div class="grid gap-3 sm:grid-cols-2">
                                        @foreach ([
        'shared' => ['Shared hosting', $sharedPrice . ' / month per site', 'Runs on Lifna\'s managed servers alongside other sites. Right for most sites, and free while you build.', true],
        'dedicated' => ['Dedicated server', $dedicatedFromPence ? 'Servers from £' . number_format($dedicatedFromPence / 100, 2) . ' / month' : 'Your own server', 'A server that runs only your sites, at the provider and in the region you pick.', $podsEnabled],
    ] as $value => [$label, $price, $description, $enabled])
                                            <div class="rounded-card border border-line p-3 has-[:checked]:border-fg"
                                                data-hosting-option="{{ $value }}">
                                                <x-lifna::radio name="hosting" :value="$value" :id="'hosting-' . $value" :label="$label" :description="$price . '. ' . $description . ($enabled ? '' : ' Coming soon.')"
                                                    :checked="$selectedHosting === $value" :disabled="!$enabled || ($value === 'shared' && $sharedRefusal)" />
                                                @if ($value === 'shared')
                                                    <p class="{{ $sharedRefusal ? '' : 'hidden' }} ml-6 mt-1 text-xs font-medium text-warning-fg"
                                                        data-shared-refusal><span data-shared-refusal-text>{{ $sharedRefusal }}</span></p>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                    @error('hosting')
                                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                                    @enderror
                                </fieldset>
                            @endif

                            @if ($pooledOffered)
                                @include('sites.partials.create-server-picker')
                            @endif

                            <div class="grid gap-4 sm:grid-cols-3">
                                <div>
                                    <x-lifna::label for="php_version">PHP version</x-lifna::label>
                                    <x-lifna::select id="php_version" name="php_version" :error="$errors->get('php_version')">
                                        @foreach ($phpVersions as $version)
                                            <option value="{{ $version }}" @selected($selectedPhp === $version)>{{ $version }}</option>
                                        @endforeach
                                    </x-lifna::select>
                                </div>
                                <div>
                                    <x-lifna::label for="git_default_branch">Production branch</x-lifna::label>
                                    <x-lifna::input id="git_default_branch" name="git_default_branch" placeholder="main" :value="old('git_default_branch', 'main')"
                                        class="font-mono" :error="$errors->get('git_default_branch')" />
                                </div>
                                <div>
                                    <x-lifna::label for="git_develop_branch">Test branch</x-lifna::label>
                                    <x-lifna::input id="git_develop_branch" name="git_develop_branch" placeholder="develop" :value="old('git_develop_branch', 'develop')"
                                        class="font-mono" :error="$errors->get('git_develop_branch')" />
                                </div>
                            </div>
                            <p class="text-xs text-fg-muted">You can change PHP later in site settings.</p>
                        </div>
                    </details>
                </x-lifna::card>
            </div>

            <p class="text-sm text-fg-muted" data-summary-next>
                <span data-next-new class="{{ $selectedStarter === 'github' ? 'hidden' : '' }}">After it is created you finish setup in the Drupal installer,
                    where you choose the admin account and any optional recipes.</span>
                <span data-next-github class="{{ $selectedStarter === 'github' ? '' : 'hidden' }}">After cloning, install Drupal in the browser or import a
                    database from your current host.</span>
            </p>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-5">
                <x-lifna::button variant="ghost" icon="lucide:arrow-left" :href="route('sites.index')">Back</x-lifna::button>
                <div class="{{ $readyForDetails ? '' : 'hidden' }}" data-create-ready-only>
                    <x-lifna::button type="submit" icon="lucide:rocket">Create site</x-lifna::button>
                </div>
            </div>
            @csrf
        </form>
    </div>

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

            const php = document.getElementById('php_version');
            const developBranch = document.getElementById('git_develop_branch');
            const sharedHostingText = @json($sharedHostingText);

            function syncSummary() {
                document.querySelector('[data-summary-url]').textContent = (slug.value || 'your-site') + '.' + domain;
                document.querySelector('[data-summary-php]').textContent = php ? php.value : '';
                document.querySelector('[data-summary-branches]').textContent =
                    (branch?.value || 'main') + ' for Production, ' + (developBranch?.value || 'develop') + ' for Test';
                document.querySelector('[data-summary-repository]').textContent = repo?.value || '';
            }

            function syncHosting() {
                const dedicated = document.querySelector('input[name="hosting"]:checked')?.value === 'dedicated';
                const server = document.querySelector('input[name="server_id"]:checked');
                toggle(document.querySelector('[data-dedicated-step]'), !dedicated);
                document.querySelector('[data-summary-hosting]').textContent = !dedicated ? sharedHostingText :
                    'Your server: ' + (server ? server.dataset.serverName + (server.dataset.serverCost ? ' · ' + server.dataset.serverCost : '') :
                        'choose one above');
            }

            // Which part of the form is next, so the steps above always say where you are.
            function syncStep() {
                const isGithub = document.querySelector('input[name="starter"]:checked')?.value === 'github';
                const needsServer = document.querySelector('input[name="hosting"]:checked')?.value === 'dedicated';
                const step = isGithub && !repo?.value ? 0 : (needsServer && !document.querySelector('input[name="server_id"]:checked') ? 1 : 2);
                document.querySelectorAll('[data-form-step]').forEach(el => el.hidden = Number(el.dataset.formStep) !== step);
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
                    if (refusal) document.querySelector('[data-change-defaults]').open = true;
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
                toggle(document.querySelector('[data-summary-repository-row]'), !isGithub);
                toggle(document.querySelector('[data-site-details]'), !readyForDetails);
                document.querySelectorAll('[data-create-ready-only]').forEach(el => toggle(el, !readyForDetails));
                toggle(document.querySelector('[data-next-new]'), isGithub);
                toggle(document.querySelector('[data-next-github]'), !isGithub);
                syncStep();
            }

            // Ordering a server leaves this page, so keep what was typed and put it back on return.
            const draftKey = 'lifna.newSiteDraft';
            document.querySelectorAll('[data-save-site-draft]').forEach(link => link.addEventListener('click', () => {
                sessionStorage.setItem(draftKey, JSON.stringify({
                    name: name?.value || '',
                    starter: document.querySelector('input[name="starter"]:checked')?.value || '',
                    php: php?.value || '',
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
                if (php && draft.php && [...php.options].some(o => o.value === draft.php)) php.value = draft.php;
                pick('hosting', 'dedicated');
                document.querySelector('[data-change-defaults]').open = true;
                syncStarterUI();
                syncSummary();
            }

            document.querySelectorAll('input[name="starter"]').forEach(r => r.addEventListener('change', syncStarterUI));
            [php, branch, developBranch].forEach(el => el?.addEventListener('input', syncSummary));
            php?.addEventListener('change', syncSummary);
            document.querySelectorAll('input[name="hosting"], input[name="server_id"]').forEach(r => r.addEventListener('change', () => {
                syncHosting();
                syncStep();
            }));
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
