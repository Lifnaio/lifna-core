@php
    $isFirstSite = $isFirstSite ?? false;
    $githubRepositories = $githubRepositories ?? [];
    $githubError = $githubError ?? null;
    $githubConnected = auth()->user()?->hasGithubConnection();
    $phpVersions = $phpVersions ?? \App\Models\Site::phpVersionsForNewSites();
    $starters = $starters ?? config('lifna.site_starters');
    $githubImportRefusal = $githubImportRefusal ?? null;
    $choices = $starters + [
        'github' => [
            'label' => 'Import from GitHub',
            'icon' => 'lucide:github',
            'tagline' => 'Existing project',
            'description' => 'Bring an existing Drupal repository. Lifna clones it and runs composer install.',
            'highlights' => ['Deploys when you push', 'Production and test branches', 'Private repositories supported'],
            'unavailable' => $githubImportRefusal,
        ],
    ];
    $selectedStarter = old('starter') ?: (old('type') === 'github' ? 'github' : old('drupal_package', 'drupal/cms'));
    $selectedStarter =
        array_key_exists($selectedStarter, $choices) && blank($choices[$selectedStarter]['unavailable'] ?? null) ? $selectedStarter : 'drupal/cms';
    $selectedGithubRepository = old('github_repository');
    $selectedPhp = old('php_version', config('lifna.default_php_version'));
    $readyForDetails = $selectedStarter !== 'github' || ($githubConnected && filled($selectedGithubRepository));
    $inputClass = 'block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700';
@endphp

<x-app-layout title="Create a new site">
    <x-page-header title="Create a new site" subtitle="Pick a starting point, name it, and Lifna has it running in about a minute." icon="lucide:plus-circle"
        :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'New site']]" />

    <form method="POST" action="{{ route('sites.store') }}" class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr),340px]" data-create-site-form>
        @csrf

        <div class="min-w-0 space-y-5">
            @if ($isFirstSite)
                <div class="flex items-start gap-3 rounded-xl border border-purple-200 bg-purple-50/70 px-5 py-4">
                    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-700 text-white">
                        <iconify-icon class="text-lg" icon="lucide:wand-sparkles"></iconify-icon>
                    </span>
                    <div class="text-sm">
                        <p class="font-semibold text-slate-900">Quick start picked for you</p>
                        <p class="mt-0.5 text-slate-600">We've selected <strong class="font-semibold text-slate-900">Drupal CMS</strong> on a free
                            <code class="rounded bg-white px-1 text-xs">.{{ config('lifna.domain') }}</code> URL. Give it a name and create it. You can add a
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
                            @php($unavailable = $choice['unavailable'] ?? null)
                            <label class="{{ $unavailable ? 'cursor-not-allowed' : 'cursor-pointer' }} relative block" data-starter-option="{{ $value }}"
                                @if ($unavailable) aria-disabled="true" @endif>
                                <input type="radio" name="starter" value="{{ $value }}" class="peer sr-only" @checked($selectedStarter === $value)
                                    @disabled($unavailable)
                                    @if ($unavailable) aria-describedby="starter-unavailable-{{ $loop->index }}" @endif>
                                <span
                                    class="{{ $unavailable ? 'bg-slate-50 opacity-70' : 'bg-white hover:border-purple-300' }} flex h-full items-start gap-3 rounded-xl border border-slate-200 p-4 transition-colors peer-checked:border-purple-500 peer-checked:bg-purple-50/60 peer-checked:ring-1 peer-checked:ring-purple-500 peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500/40">
                                    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-100 text-purple-700">
                                        <iconify-icon class="text-lg" icon="{{ $choice['icon'] }}"></iconify-icon>
                                    </span>
                                    <span class="min-w-0 flex-1 pr-5">
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm font-semibold text-slate-900">{{ $choice['label'] }}</span>
                                            <x-badge class="!px-2 !py-0.5"
                                                :tone="$loop->first ? 'purple' : 'neutral'">{{ $unavailable ? 'Not available yet' : $choice['tagline'] }}</x-badge>
                                        </span>
                                        <span class="mt-1 block text-xs leading-relaxed text-slate-500">{{ $choice['description'] }}</span>
                                        @if ($unavailable)
                                            <span id="starter-unavailable-{{ $loop->index }}"
                                                class="mt-2 flex items-start gap-1.5 text-xs font-medium text-amber-700">
                                                <iconify-icon class="mt-px flex-shrink-0" icon="lucide:info"></iconify-icon>
                                                <span>{{ $unavailable }}</span>
                                            </span>
                                        @endif
                                    </span>
                                </span>
                                <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-purple-600 peer-checked:block"
                                    icon="lucide:circle-check"></iconify-icon>
                            </label>
                        @endforeach
                    </div>
                    @error('starter')
                        <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                    @error('drupal_package')
                        <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </fieldset>
            </x-card>

            <div id="github-import-step" class="{{ $selectedStarter === 'github' ? '' : 'hidden' }}">
                <x-card title="GitHub repository" subtitle="Choose the repository Lifna should import.">
                    @if ($githubConnected)
                        <label for="github_repository" class="mb-1 block text-sm font-medium text-slate-700">Repository</label>
                        <select id="github_repository" name="github_repository" class="{{ $inputClass }}">
                            <option value="">Choose a repository</option>
                            @foreach ($githubRepositories as $repo)
                                <option value="{{ $repo['full_name'] }}" data-default-branch="{{ $repo['default_branch'] }}" @selected($selectedGithubRepository === $repo['full_name'])>
                                    {{ $repo['full_name'] }}{{ $repo['private'] ? ' · private' : '' }}
                                </option>
                            @endforeach
                        </select>
                        @error('github_repository')
                            <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                        @if ($githubError)
                            <p class="mt-1 text-xs text-amber-700">{{ $githubError }}</p>
                        @elseif (empty($githubRepositories))
                            <p class="mt-1 text-xs text-slate-500">No repositories were returned by GitHub.</p>
                        @elseif (!$githubInstallUrl)
                            <p class="mt-1 text-xs text-slate-500">Private repositories use your encrypted GitHub connection.</p>
                        @endif
                        @if ($githubInstallUrl)
                            <p class="mt-1 text-xs text-slate-500">
                                Lifna only gets access to the repositories you install its GitHub App on.
                                <a href="{{ $githubInstallUrl }}" class="font-medium text-slate-900 underline">Install it on a repository</a>
                                then come back and choose it here.
                            </p>
                        @endif
                    @else
                        <div
                            class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="text-sm text-slate-600">
                                <p class="font-semibold text-slate-900">Connect GitHub to choose a repository</p>
                                <p class="mt-0.5 text-xs">You will come back here before entering the site name.</p>
                            </div>
                            @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
                                <x-button :href="route('github.connect', ['return_to' => 'sites.create'])" variant="secondary" icon="lucide:github" class="whitespace-nowrap">
                                    Connect GitHub
                                </x-button>
                            @else
                                <span class="text-xs font-medium text-amber-700">GitHub is not configured.</span>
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
                                <label for="name" class="mb-1 block text-sm font-medium text-slate-700">Site name</label>
                                <input id="name" name="name" type="text" required placeholder="My Drupal Site" value="{{ old('name') }}"
                                    data-slug-source="name" autocomplete="off" class="{{ $inputClass }}">
                                @error('name')
                                    <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label for="slug" class="mb-1 block text-sm font-medium text-slate-700">
                                    Site URL <span class="text-xs font-normal text-slate-400">(from the site name)</span>
                                </label>
                                <div class="flex rounded-lg shadow-sm">
                                    <input id="slug" name="slug" type="text" required readonly value="{{ old('slug') }}" data-slug-target="slug"
                                        pattern="[a-z0-9\-]+" placeholder="my-drupal-site"
                                        class="min-w-0 flex-1 cursor-not-allowed rounded-l-lg rounded-r-none border-slate-300 bg-slate-50 font-mono text-sm text-slate-700 shadow-sm">
                                    <span
                                        class="inline-flex items-center rounded-r-lg border border-l-0 border-slate-300 bg-slate-50 px-3 text-sm text-slate-500">.{{ config('lifna.domain') }}</span>
                                </div>
                                @error('slug')
                                    <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <div id="import-fields" class="grid gap-4 md:grid-cols-2 {{ $selectedStarter === 'github' ? '' : 'hidden' }}">
                            <div>
                                <label for="git_default_branch" class="mb-1 block text-sm font-medium text-slate-700">Production branch</label>
                                <input id="git_default_branch" name="git_default_branch" type="text" placeholder="main"
                                    value="{{ old('git_default_branch', 'main') }}" class="{{ $inputClass }} font-mono">
                            </div>
                            <div>
                                <label for="git_develop_branch" class="mb-1 block text-sm font-medium text-slate-700">Test branch</label>
                                <input id="git_develop_branch" name="git_develop_branch" type="text" placeholder="develop"
                                    value="{{ old('git_develop_branch', 'develop') }}" class="{{ $inputClass }} font-mono">
                            </div>
                        </div>

                        <fieldset class="border-t border-slate-100 pt-5">
                            <legend class="sr-only">PHP version</legend>
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm font-medium text-slate-700">PHP version</p>
                                    <p class="mt-0.5 text-xs text-slate-500">You can change this later in site settings.</p>
                                </div>
                                <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-1">
                                    @foreach ($phpVersions as $version)
                                        <label class="cursor-pointer">
                                            <input type="radio" name="php_version" value="{{ $version }}" class="peer sr-only"
                                                @checked($selectedPhp === $version)>
                                            <span
                                                class="block rounded-md px-4 py-1.5 text-sm font-medium text-slate-600 transition-colors hover:text-slate-900 peer-checked:bg-white peer-checked:text-purple-700 peer-checked:shadow-sm peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500/40">PHP
                                                {{ $version }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </fieldset>
                    </div>
                </x-card>
            </div>
        </div>

        <aside class="min-w-0 space-y-5 lg:sticky lg:top-6">
            <x-card title="Summary">
                @foreach ($choices as $value => $choice)
                    <div data-starter-summary="{{ $value }}" class="{{ $selectedStarter === $value ? '' : 'hidden' }}">
                        <div class="flex items-center gap-3">
                            <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-100 text-purple-700">
                                <iconify-icon class="text-lg" icon="{{ $choice['icon'] }}"></iconify-icon>
                            </span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900">{{ $choice['label'] }}</p>
                                <p class="text-xs text-slate-500">{{ $choice['tagline'] }}</p>
                            </div>
                        </div>
                        <ul class="mt-4 space-y-1.5 text-sm text-slate-700">
                            @foreach ($choice['highlights'] as $highlight)
                                <li class="flex items-start gap-2">
                                    <iconify-icon class="mt-0.5 flex-shrink-0 text-emerald-600" icon="lucide:check"></iconify-icon>
                                    {{ $highlight }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach

                <dl class="mt-4 space-y-2 border-t border-slate-100 pt-4 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">URL</dt>
                        <dd class="min-w-0 truncate font-mono text-xs text-slate-900" data-summary-url>
                            {{ old('slug') ?: 'your-site' }}.{{ config('lifna.domain') }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">Runtime</dt>
                        <dd class="text-slate-900" data-summary-php>PHP {{ $selectedPhp }}</dd>
                    </div>
                </dl>

                <p class="mt-4 flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600" data-summary-next>
                    <iconify-icon class="mt-px flex-shrink-0 text-sm text-slate-400" icon="lucide:info"></iconify-icon>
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

            <div class="rounded-xl border border-purple-200 bg-purple-50/60 px-5 py-4">
                <p class="text-sm font-semibold text-slate-900">Included free during development</p>
                <ul class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs text-slate-700">
                    @foreach (['Lifna preview URL', 'Git-managed code', 'Deploy pipeline', config('lifna.free_trial_days') . '-day free trial', 'Backups', 'Security updates'] as $perk)
                        <li class="flex items-center gap-1.5">
                            <iconify-icon class="flex-shrink-0 text-emerald-600" icon="lucide:check-circle-2"></iconify-icon> {{ $perk }}
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-slate-500">£{{ number_format(config('lifna.base_price_pence') / 100, 0) }}/month when you add a custom domain and
                    go live.</p>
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

            function syncStarterUI() {
                const starter = document.querySelector('input[name="starter"]:checked')?.value || 'drupal/cms';
                const isGithub = starter === 'github';
                const readyForDetails = !isGithub || Boolean(repo && repo.value);

                toggle(document.getElementById('github-import-step'), !isGithub);
                toggle(document.getElementById('import-fields'), !isGithub);
                toggle(document.querySelector('[data-site-details]'), !readyForDetails);
                document.querySelectorAll('[data-create-ready-only]').forEach(el => toggle(el, !readyForDetails));
                document.querySelectorAll('[data-starter-summary]').forEach(el => toggle(el, el.dataset.starterSummary !== starter));
                toggle(document.querySelector('[data-next-new]'), isGithub);
                toggle(document.querySelector('[data-next-github]'), !isGithub);
            }

            document.querySelectorAll('input[name="starter"]').forEach(r => r.addEventListener('change', syncStarterUI));
            document.querySelectorAll('input[name="php_version"]').forEach(r => r.addEventListener('change', syncSummary));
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

            if (repo?.value) repo.dispatchEvent(new Event('change'));
            syncStarterUI();
            syncSummary();
        })();
    </script>
</x-app-layout>
