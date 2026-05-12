<x-app-layout title="Create a new site">
    <x-page-header title="Create a new site" subtitle="Provisioning takes about 60 seconds." icon="lucide:plus-circle" :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'New site']]" />

    <div class="max-w-2xl">
        @php $isFirstSite = $isFirstSite ?? false; @endphp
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
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    @foreach ([['new', 'lucide:sparkles', 'New Drupal site', 'Drupal CMS with best-practice setup'], ['github', 'lucide:github', 'Import from GitHub', 'Existing Drupal repo'], ['gitlab', 'lucide:gitlab', 'Import from GitLab', 'Existing Drupal repo']] as [$value, $icon, $label, $desc])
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
                        <div>
                            <label for="git_remote_url" class="block text-sm font-medium text-slate-700 mb-1">Repository URL</label>
                            <input id="git_remote_url" name="git_remote_url" type="url" placeholder="https://github.com/org/repo.git"
                                value="{{ old('git_remote_url') }}"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                            <p class="mt-1 text-xs text-slate-500">For private repos, enter a personal access token below.</p>
                        </div>
                        <div>
                            <label for="git_token" class="block text-sm font-medium text-slate-700 mb-1">
                                Access token <span class="text-slate-400 font-normal">(private repos only, stored encrypted)</span>
                            </label>
                            <input id="git_token" name="git_token" type="password" placeholder="ghp_..." autocomplete="new-password"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                        </div>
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

            <x-card padding="px-6 py-5" class="bg-purple-50 border-purple-200">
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

            <div class="flex gap-3">
                <x-button :href="route('dashboard')" variant="secondary" class="flex-1 justify-center">Cancel</x-button>
                <x-button variant="primary" iconRight="lucide:arrow-right" class="flex-1 justify-center">Create site</x-button>
            </div>
        </form>
    </div>

    <script>
        function syncTypeUI() {
            const checked = document.querySelector('input[name="type"]:checked');
            const isNew = checked && checked.value === 'new';
            document.getElementById('import-fields')?.classList.toggle('hidden', isNew);
            document.getElementById('drupal-flavor-block')?.classList.toggle('hidden', !isNew);
        }
        document.querySelectorAll('input[name="type"]').forEach(r => r.addEventListener('change', syncTypeUI));
        syncTypeUI();
        (function() {
            const name = document.getElementById('name');
            const slug = document.getElementById('slug');
            if (!name || !slug) return;
            const slugify = s => s.toString().toLowerCase().trim()
                .replace(/[^a-z0-9\s-]/g, '').replace(/\s+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 63);
            name.addEventListener('input', () => {
                slug.value = slugify(name.value);
            });
        })();
    </script>
</x-app-layout>
