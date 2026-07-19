@php($selectedEnvironmentId = (int) old('environment_id', $selectedEnvironment?->id ?? 0))

<x-app-layout title="Download for DDEV" :currentSite="$site">
    <x-page-header title="Download for DDEV / local development" icon="lucide:download" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Download for local']]" />

    <div class="max-w-2xl space-y-5">
        <x-card tone="warning" padding="px-6 py-5">
            <div class="flex items-start gap-3">
                <iconify-icon icon="lucide:alert-triangle" class="text-amber-700 text-xl flex-shrink-0 mt-0.5"></iconify-icon>
                <div>
                    <p class="font-semibold text-slate-900">GDPR reminder</p>
                    <p class="text-sm text-slate-700 mt-1">
                        This download may contain personal data from your site's database — user accounts, form submissions, content.
                        By downloading, you confirm you have a lawful basis to transfer this data to your local machine and will
                        handle it in accordance with your data protection obligations.
                    </p>
                </div>
            </div>
        </x-card>

        <x-card title="Local development setup">
            <div class="prose prose-sm max-w-none text-slate-700">
                <ol>
                    <li>Install <a href="https://ddev.readthedocs.io" target="_blank" class="text-purple-700">DDEV</a> on your machine</li>
                    <li>Choose <strong>Lifna local dev kit</strong> below for a ready-to-run bundle</li>
                    <li>Extract the archive into an empty folder and run <code class="bg-slate-100 px-1 rounded">./lifna-local-setup.sh</code></li>
                    <li>Use <code class="bg-slate-100 px-1 rounded">ddev pull lifna</code>, <code class="bg-slate-100 px-1 rounded">ddev push lifna</code>, and
                        <code class="bg-slate-100 px-1 rounded">ddev lifna status</code>
                    </li>
                </ol>
                <p class="text-xs text-slate-500 mt-2">
                    Lifna writes the environment manifest first, then includes <code class="bg-slate-100 px-1 rounded">.ddev/config.yaml</code>, <code
                        class="bg-slate-100 px-1 rounded">.ddev/providers/lifna.yaml</code>, <code class="bg-slate-100 px-1 rounded">CLAUDE.md</code>,
                    <code class="bg-slate-100 px-1 rounded">AGENTS.md</code>, database, files, and code archives. Git repository URL: <code
                        class="bg-slate-100 px-1 rounded">{{ $site->git_remote_url ?? '[Internal Lifna repo]' }}</code>
                </p>
            </div>
        </x-card>

        <x-card title="DDEV access token">
            @if (session('local_access_token'))
                @php($localAccessToken = session('local_access_token'))
                @php($baseUrl = rtrim(config('app.url'), '/'))
                @php($isTrustedBaseUrl = in_array($baseUrl, ['https://app.lifna.io', 'https://app.lifna.com'], true))
                @php($connectCommand = 'ddev lifna connect --site=' . $localAccessToken['site_slug'] . ' --environment=' . $localAccessToken['environment_slug'] . ($isTrustedBaseUrl ? '' : ' --base-url=' . $baseUrl . ' --dev'))
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950 mb-4">
                    <p class="font-semibold">Token for
                        {{ $localAccessToken['scope'] ?? $localAccessToken['site_slug'] . '/' . $localAccessToken['environment_slug'] }}</p>
                    <p class="mt-2 text-xs text-emerald-800">Copy this token now; Lifna only shows it once. Paste it when <code>ddev lifna connect</code>
                        prompts for <code>LIFNA_TOKEN</code>.</p>
                    <pre class="mt-3 overflow-x-auto rounded bg-white p-3 text-xs text-slate-900">{{ $localAccessToken['plain'] }}</pre>
                    <p class="mt-3 text-xs text-emerald-800">Then run this from your DDEV project:</p>
                    <pre class="mt-2 overflow-x-auto rounded bg-white p-3 text-xs text-slate-900">{{ $connectCommand }}</pre>
                    <p class="mt-2 text-xs text-emerald-800">Expires {{ $localAccessToken['expires_at'] }}.</p>
                </div>
            @endif

            <form method="POST" action="{{ route('sites.local-access-tokens.store', $site->slug) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="token_environment_id" class="block text-sm font-medium text-slate-700 mb-1">Linked Lifna environment</label>
                    <select id="token_environment_id" name="environment_id"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        <option value="" @selected($selectedEnvironmentId === 0)>Account-wide token (all sites you can access)</option>
                        @foreach ($site->environments as $env)
                            <option value="{{ $env->id }}" @selected($selectedEnvironmentId === $env->id)>{{ $env->name }} ({{ $env->slug }})</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="token_name" class="block text-sm font-medium text-slate-700 mb-1">Token name</label>
                    <input id="token_name" name="name" type="text" value="DDEV local"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                        <input type="checkbox" name="abilities[]" value="pull" checked class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        Pull
                    </label>
                    <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                        <input type="checkbox" name="abilities[]" value="push" checked class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        Push
                    </label>
                    <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                        <input type="checkbox" name="abilities[]" value="lifecycle" checked
                            class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        Spinup / pause
                    </label>
                </div>

                <input type="hidden" name="expires_in_days" value="90">

                <x-button variant="secondary" iconRight="lucide:key-round" class="w-full justify-center">Create DDEV token</x-button>
            </form>
        </x-card>

        <x-card title="Prepare export">
            <form method="POST" action="{{ route('exports.store', $site->slug) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="environment_id" class="block text-sm font-medium text-slate-700 mb-1">Environment to export from</label>
                    <select id="environment_id" name="environment_id" required
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        @foreach ($site->environments->where('status', 'active') as $env)
                            <option value="{{ $env->id }}" @selected($selectedEnvironmentId === $env->id)>{{ $env->name }} ({{ $env->branch }})</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="type" class="block text-sm font-medium text-slate-700 mb-1">Export type</label>
                    <select id="type" name="type"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        <option value="local_dev_kit">Lifna local dev kit — DDEV + Claude (.tar.gz)</option>
                        <option value="site_db">Database only (.sql.gz)</option>
                        <option value="site_files">Uploaded files only (.tar.gz)</option>
                        <option value="site_code">Code only — composer.json + custom modules/themes (.tar.gz)</option>
                        <option value="full_site">Everything — database + files + code (.tar.gz)</option>
                    </select>
                </div>

                <label class="flex items-start gap-3 text-sm text-slate-700">
                    <input type="checkbox" name="gdpr_acknowledged" value="1" required
                        class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span>I acknowledge this export may contain personal data and confirm I will handle it responsibly</span>
                </label>

                <x-button variant="primary" iconRight="lucide:download" class="w-full justify-center">Prepare export</x-button>
            </form>
        </x-card>
    </div>
</x-app-layout>
