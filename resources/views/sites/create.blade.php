<x-app-layout title="Create a new site">
    <x-page-header title="Create a new site" subtitle="Provisioning takes about 60 seconds." icon="lucide:plus-circle" :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'New site']]" />

    <div class="max-w-2xl">
        @php
            $isFirstSite = $isFirstSite ?? false;
            $githubRepositories = $githubRepositories ?? [];
            $githubError = $githubError ?? null;
            $githubConnected = auth()->user()?->hasGithubConnection();
            $selectedType = old('type', 'new');
            $selectedGithubRepository = old('github_repository');
            $readyForDetails = $selectedType !== 'github' || ($githubConnected && filled($selectedGithubRepository));
            $phpVersions = $phpVersions ?? config('lifna.supported_php_versions');
        @endphp
        @if ($isFirstSite)
            <x-card padding="px-6 py-5" class="mb-5 bg-purple-50 border-purple-200">
                <div class="flex items-start gap-3">
                    <div class="w-10 h-10 rounded-full bg-purple-700 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:wand-sparkles" class="text-white text-xl"></iconify-icon>
                    </div>
                    <div>
                        <p class="font-semibold text-slate-900">Quick start picked for you</p>
                        <p class="text-sm text-slate-700 mt-1">
                            For your first site we've defaulted to <strong>New Drupal CMS</strong> on a free <code
                                class="bg-white px-1 rounded">.lifna.io</code> URL. Just give it a name and click create — you can add a custom domain later.
                        </p>
                    </div>
                </div>
            </x-card>
        @endif

        <form method="POST" action="{{ route('sites.store') }}" class="space-y-5">
            @csrf

            <x-card title="How would you like to start?">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    @foreach ([['new', 'lucide:sparkles', 'New Drupal site', 'Drupal CMS with best-practice setup'], ['github', 'lucide:github', 'Import from GitHub', 'Existing Drupal repo']] as [$value, $icon, $label, $desc])
                        <label class="relative cursor-pointer">
                            <input type="radio" name="type" value="{{ $value }}" class="sr-only peer"
                                {{ old('type', 'new') === $value ? 'checked' : '' }}>
                            <div
                                class="border-2 border-slate-200 rounded-xl p-4 peer-checked:border-purple-700 peer-checked:bg-purple-50 hover:border-slate-300 transition-colors">
                                <iconify-icon icon="{{ $icon }}" class="text-2xl text-purple-700 block mb-2"></iconify-icon>
                                <div class="text-sm font-semibold text-slate-900">{{ $label }}</div>
                                <div class="text-xs text-slate-500 mt-1">{{ $desc }}</div>
                            </div>
                        </label>
                    @endforeach
                </div>
            </x-card>

            <div id="github-import-step" class="{{ $selectedType === 'github' ? '' : 'hidden' }}">
                <x-card title="GitHub repository" subtitle="Connect GitHub first, then choose the repository Lifna should import.">
                    <div class="space-y-4">
                        @if ($githubConnected)
                            <div>
                                <label for="github_repository" class="block text-sm font-medium text-slate-700 mb-1">Repository</label>
                                <select id="github_repository" name="github_repository"
                                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                    <option value="">Choose a repository</option>
                                    @foreach ($githubRepositories as $repo)
                                        <option value="{{ $repo['full_name'] }}" data-default-branch="{{ $repo['default_branch'] }}"
                                            @selected($selectedGithubRepository === $repo['full_name'])>
                                            {{ $repo['full_name'] }}{{ $repo['private'] ? ' · private' : '' }}
                                        </option>
                                    @endforeach
                                </select>
                                @if ($githubError)
                                    <p class="mt-1 text-xs text-amber-700">{{ $githubError }}</p>
                                @elseif (empty($githubRepositories))
                                    <p class="mt-1 text-xs text-slate-500">No repositories were returned by GitHub.</p>
                                @else
                                    <p class="mt-1 text-xs text-slate-500">Private repositories use your encrypted GitHub connection.</p>
                                @endif
                            </div>
                        @else
                            <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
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
                            </div>
                        @endif
                    </div>
                </x-card>
            </div>

            <div data-site-details class="{{ $readyForDetails ? '' : 'hidden' }}">
                <x-card title="Site details">
                    <div class="space-y-5">
                        <div>
                            <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Site name</label>
                            <input id="name" name="name" type="text" required placeholder="My Drupal Site" value="{{ old('name') }}"
                                data-slug-source="name"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        </div>

                        <div>
                            <label for="slug" class="block text-sm font-medium text-slate-700 mb-1">
                                Site URL <span class="text-slate-400 font-normal text-xs">(generated from the site name)</span>
                            </label>
                            <div class="flex rounded-lg shadow-sm">
                                <span
                                    class="inline-flex items-center px-3 rounded-l-lg border border-r-0 border-slate-300 bg-slate-50 text-slate-500 text-sm">https://</span>
                                <input id="slug" name="slug" type="text" required readonly value="{{ old('slug') }}" data-slug-target="slug"
                                    class="flex-1 rounded-none border-slate-300 bg-slate-50 text-slate-700 shadow-sm text-sm cursor-not-allowed font-mono"
                                    pattern="[a-z0-9\-]+">
                                <span
                                    class="inline-flex items-center px-3 rounded-r-lg border border-l-0 border-slate-300 bg-slate-50 text-slate-500 text-sm">.{{ config('lifna.domain') }}</span>
                            </div>
                        </div>

                        <div id="drupal-flavor-block">
                            <label class="block text-sm font-medium text-slate-700 mb-1">Drupal flavor</label>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                @foreach ([['drupal/cms', 'Drupal CMS', 'Curated distribution with admin UI, recipes, ready-made content types'], ['drupal/recommended-project', 'Drupal core', 'Bare Drupal — start from scratch, add only what you need']] as [$value, $label, $desc])
                                    <label class="relative cursor-pointer">
                                        <input type="radio" name="drupal_package" value="{{ $value }}" class="sr-only peer"
                                            {{ old('drupal_package', 'drupal/cms') === $value ? 'checked' : '' }}>
                                        <div
                                            class="border-2 border-slate-200 rounded-xl p-3 peer-checked:border-purple-700 peer-checked:bg-purple-50 hover:border-slate-300 transition-colors">
                                            <div class="text-sm font-semibold text-slate-900">{{ $label }}</div>
                                            <div class="text-xs text-slate-500 mt-0.5">{{ $desc }}</div>
                                        </div>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <div id="import-fields" class="space-y-4 hidden">
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label for="git_default_branch" class="block text-sm font-medium text-slate-700 mb-1">Production branch</label>
                                    <input id="git_default_branch" name="git_default_branch" type="text" placeholder="main"
                                        value="{{ old('git_default_branch', 'main') }}"
                                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                                </div>
                                <div>
                                    <label for="git_develop_branch" class="block text-sm font-medium text-slate-700 mb-1">Test branch</label>
                                    <input id="git_develop_branch" name="git_develop_branch" type="text" placeholder="develop"
                                        value="{{ old('git_develop_branch', 'develop') }}"
                                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                                </div>
                            </div>
                        </div>
                    </div>
                </x-card>

                <x-card title="Runtime" class="mt-5">
                    <label class="block">
                        <span class="block text-sm font-medium text-slate-700 mb-1">PHP version</span>
                        <select name="php_version"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            @foreach ($phpVersions as $version)
                                <option value="{{ $version }}" @selected(old('php_version', config('lifna.default_php_version')) === $version)>PHP {{ $version }}</option>
                            @endforeach
                        </select>
                    </label>
                </x-card>
            </div>

            <x-card padding="px-6 py-5" class="bg-purple-50 border-purple-200 {{ $readyForDetails ? '' : 'hidden' }}" data-create-ready-only>
                <p class="text-sm font-semibold text-slate-900 mb-2">Included free during development</p>
                <ul class="grid grid-cols-2 sm:grid-cols-3 gap-y-1.5 gap-x-4 text-sm text-slate-700">
                    @foreach (['Lifna preview URL', 'Git-managed code', 'Deploy pipeline', '60-day free trial', 'Backups', 'Security updates'] as $perk)
                        <li class="flex items-center gap-1.5">
                            <iconify-icon icon="lucide:check-circle-2" class="text-emerald-600"></iconify-icon> {{ $perk }}
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-slate-500">£25/month when you add a custom domain and go live.</p>
            </x-card>

            <div class="flex gap-3 {{ $readyForDetails ? '' : 'hidden' }}" data-create-ready-only>
                <x-button :href="route('dashboard')" variant="secondary" class="flex-1 justify-center">Cancel</x-button>
                <x-button variant="primary" iconRight="lucide:arrow-right" class="flex-1 justify-center">Create site</x-button>
            </div>
        </form>
    </div>

    <script>
        const slugifySiteName = s => s.toString().toLowerCase().trim()
            .replace(/[^a-z0-9\s-]/g, '').replace(/\s+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 63);

        function syncTypeUI() {
            const checked = document.querySelector('input[name="type"]:checked');
            const type = checked ? checked.value : 'new';
            const isNew = type === 'new';
            const isGithub = type === 'github';
            const repo = document.getElementById('github_repository');
            const repoSelected = Boolean(repo && repo.value);
            const readyForDetails = isNew || (isGithub && repoSelected);

            document.getElementById('github-import-step')?.classList.toggle('hidden', !isGithub);
            document.querySelector('[data-site-details]')?.classList.toggle('hidden', !readyForDetails);
            document.querySelectorAll('[data-create-ready-only]').forEach(el => el.classList.toggle('hidden', !readyForDetails));
            document.getElementById('import-fields')?.classList.toggle('hidden', !isGithub);
            document.getElementById('drupal-flavor-block')?.classList.toggle('hidden', !isNew);
        }
        document.querySelectorAll('input[name="type"]').forEach(r => r.addEventListener('change', syncTypeUI));
        syncTypeUI();
        (function() {
            const repo = document.getElementById('github_repository');
            const branch = document.getElementById('git_default_branch');
            if (!repo) return;
            const syncRepoFields = () => {
                const selected = repo.options[repo.selectedIndex];
                const name = document.getElementById('name');
                const slug = document.getElementById('slug');
                if (repo.value && selected) {
                    if (branch && selected.dataset.defaultBranch) branch.value = selected.dataset.defaultBranch;
                    if (name && !name.value) {
                        name.value = repo.value.split('/').pop().replace(/[-_]+/g, ' ');
                        if (slug) slug.value = slugifySiteName(name.value);
                    }
                }
                syncTypeUI();
            };
            repo.addEventListener('change', syncRepoFields);
            syncRepoFields();
        })();
        (function() {
            const name = document.getElementById('name');
            const slug = document.getElementById('slug');
            if (!name || !slug) return;
            name.addEventListener('input', () => {
                slug.value = slugifySiteName(name.value);
            });
        })();
    </script>
</x-app-layout>
