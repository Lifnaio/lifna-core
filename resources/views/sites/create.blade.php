<x-app-layout title="Create a new site">
    <div class="max-w-2xl mx-auto">
        <div class="mb-6">
            <h1 class="text-2xl font-bold text-gray-900">Create a new site</h1>
            <p class="text-sm text-gray-500 mt-1">Your site will be provisioned and ready in about 1-2 minutes.</p>
        </div>

        <form method="POST" action="{{ route('sites.store') }}" class="space-y-8">
            @csrf

            {{-- Step 1: How to create --}}
            <div class="bg-white rounded-xl border border-gray-200 p-6">
                <h2 class="text-base font-semibold text-gray-900 mb-4">1. How would you like to start?</h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <label class="relative cursor-pointer">
                        <input type="radio" name="type" value="new" class="sr-only peer" {{ old('type', 'new') === 'new' ? 'checked' : '' }}>
                        <div class="border-2 rounded-lg p-4 peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                            <iconify-icon icon="lucide:sparkles" class="text-2xl text-purple-600 block mb-2"></iconify-icon>
                            <div class="text-sm font-semibold text-gray-900">New Drupal site</div>
                            <div class="text-xs text-gray-500 mt-1">Drupal CMS with best-practice setup</div>
                        </div>
                    </label>
                    <label class="relative cursor-pointer">
                        <input type="radio" name="type" value="github" class="sr-only peer" {{ old('type') === 'github' ? 'checked' : '' }}>
                        <div class="border-2 rounded-lg p-4 peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                            <iconify-icon icon="lucide:github" class="text-2xl text-gray-900 block mb-2"></iconify-icon>
                            <div class="text-sm font-semibold text-gray-900">Import from GitHub</div>
                            <div class="text-xs text-gray-500 mt-1">Existing Drupal repo</div>
                        </div>
                    </label>
                    <label class="relative cursor-pointer">
                        <input type="radio" name="type" value="gitlab" class="sr-only peer" {{ old('type') === 'gitlab' ? 'checked' : '' }}>
                        <div class="border-2 rounded-lg p-4 peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                            <iconify-icon icon="lucide:gitlab" class="text-2xl text-orange-600 block mb-2"></iconify-icon>
                            <div class="text-sm font-semibold text-gray-900">Import from GitLab</div>
                            <div class="text-xs text-gray-500 mt-1">Existing Drupal repo</div>
                        </div>
                    </label>
                </div>
            </div>

            {{-- Step 2: Site details --}}
            <div class="bg-white rounded-xl border border-gray-200 p-6 space-y-5">
                <h2 class="text-base font-semibold text-gray-900">2. Site details</h2>

                <div>
                    <label for="name" class="block text-sm font-medium text-gray-700 mb-1">Site name</label>
                    <input id="name" name="name" type="text" required placeholder="My Drupal Site"
                           value="{{ old('name') }}"
                           data-slug-source="name"
                           class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                </div>

                <div>
                    <label for="slug" class="block text-sm font-medium text-gray-700 mb-1">
                        Site URL
                        <span class="text-gray-400 font-normal text-xs ml-1">(generated from the site name)</span>
                    </label>
                    <div class="flex rounded-lg shadow-sm">
                        <span class="inline-flex items-center px-3 rounded-l-lg border border-r-0 border-gray-300 bg-gray-50 text-gray-500 text-sm">https://</span>
                        <input id="slug" name="slug" type="text" required readonly
                               value="{{ old('slug') }}"
                               data-slug-target="slug"
                               class="flex-1 rounded-none border-gray-300 bg-gray-50 text-gray-700 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm cursor-not-allowed"
                               pattern="[a-z0-9\-]+">
                        <span class="inline-flex items-center px-3 rounded-r-lg border border-l-0 border-gray-300 bg-gray-50 text-gray-500 text-sm">.{{ config('lifna.domain') }}</span>
                    </div>
                </div>

                {{-- Drupal flavor (only relevant for "new" sites) --}}
                <div id="drupal-flavor-block">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Drupal flavor</label>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label class="relative cursor-pointer">
                            <input type="radio" name="drupal_package" value="drupal/cms" class="sr-only peer" {{ old('drupal_package', 'drupal/cms') === 'drupal/cms' ? 'checked' : '' }}>
                            <div class="border-2 rounded-lg p-3 peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                                <div class="text-sm font-semibold text-gray-900">Drupal CMS</div>
                                <div class="text-xs text-gray-500 mt-0.5">Curated distribution with admin UI, recipes, ready-made content types</div>
                            </div>
                        </label>
                        <label class="relative cursor-pointer">
                            <input type="radio" name="drupal_package" value="drupal/recommended-project" class="sr-only peer" {{ old('drupal_package') === 'drupal/recommended-project' ? 'checked' : '' }}>
                            <div class="border-2 rounded-lg p-3 peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                                <div class="text-sm font-semibold text-gray-900">Drupal core</div>
                                <div class="text-xs text-gray-500 mt-0.5">Bare Drupal — start from scratch, add only what you need</div>
                            </div>
                        </label>
                    </div>
                </div>

                {{-- Import fields (shown for github/gitlab) --}}
                <div id="import-fields" class="space-y-4 hidden">
                    <div>
                        <label for="git_remote_url" class="block text-sm font-medium text-gray-700 mb-1">Repository URL</label>
                        <input id="git_remote_url" name="git_remote_url" type="url" placeholder="https://github.com/org/repo.git"
                               value="{{ old('git_remote_url') }}"
                               class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        <p class="mt-1 text-xs text-gray-500">For private repos, enter a personal access token below</p>
                    </div>
                    <div>
                        <label for="git_token" class="block text-sm font-medium text-gray-700 mb-1">
                            Access token <span class="text-gray-400 font-normal">(private repos only, stored encrypted)</span>
                        </label>
                        <input id="git_token" name="git_token" type="password" placeholder="ghp_..."
                               class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label for="git_default_branch" class="block text-sm font-medium text-gray-700 mb-1">Production branch</label>
                            <input id="git_default_branch" name="git_default_branch" type="text" placeholder="main" value="{{ old('git_default_branch', 'main') }}"
                                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        </div>
                        <div>
                            <label for="git_develop_branch" class="block text-sm font-medium text-gray-700 mb-1">Test branch</label>
                            <input id="git_develop_branch" name="git_develop_branch" type="text" placeholder="develop" value="{{ old('git_develop_branch', 'develop') }}"
                                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        </div>
                    </div>
                </div>
            </div>

            {{-- What you get --}}
            <div class="bg-purple-50 rounded-xl border border-purple-200 p-5">
                <h3 class="text-sm font-semibold text-purple-900 mb-3">Included free during development</h3>
                <ul class="grid grid-cols-2 gap-2 text-xs text-purple-700">
                    <li class="flex items-center gap-1.5">✓ Lifna preview URL</li>
                    <li class="flex items-center gap-1.5">✓ Git-managed code</li>
                    <li class="flex items-center gap-1.5">✓ Deploy pipeline</li>
                    <li class="flex items-center gap-1.5">✓ Free for 60 days</li>
                    <li class="flex items-center gap-1.5">✓ Backups</li>
                    <li class="flex items-center gap-1.5">✓ Security updates</li>
                </ul>
                <p class="mt-3 text-xs text-purple-600">£25/month when you add a custom domain and go live.</p>
            </div>

            <div class="flex gap-3">
                <a href="{{ route('dashboard') }}" class="flex-1 text-center py-2.5 px-4 border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors">
                    Cancel
                </a>
                <button type="submit" class="flex-1 py-2.5 px-4 bg-purple-600 border border-transparent rounded-lg text-sm font-semibold text-white hover:bg-purple-700 transition-colors">
                    Create site →
                </button>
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

        // Auto-fill slug from name (slug field is readonly so no user override)
        (function () {
            const nameInput = document.getElementById('name');
            const slugInput = document.getElementById('slug');
            if (!nameInput || !slugInput) return;

            const slugify = (s) => s.toString().toLowerCase().trim()
                .replace(/[^a-z0-9\s-]/g, '')
                .replace(/\s+/g, '-')
                .replace(/-+/g, '-')
                .replace(/^-|-$/g, '')
                .slice(0, 63);

            nameInput.addEventListener('input', () => {
                slugInput.value = slugify(nameInput.value);
            });
        })();
    </script>
</x-app-layout>
