@php($selectedEnvironmentId = (int) old('environment_id', $selectedEnvironment?->id ?? 0))

<x-app-layout title="Export" :currentSite="$site">
    <x-page-header title="Export" subtitle="Prepare an archive for migration or local development." icon="lucide:download" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Export']]" />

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

        <details class="space-y-5" @if (session('local_access_token')) open @endif>
            <summary
                class="cursor-pointer rounded-lg px-1 py-2 text-sm font-semibold text-purple-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-700">
                DDEV local development setup and access token</summary>
            <x-card title="Local development setup">
                <div class="prose prose-sm max-w-none text-slate-700">
                    <ol>
                        <li>Install <a href="https://ddev.readthedocs.io" target="_blank" class="text-purple-700">DDEV</a> on your machine</li>
                        <li>Choose <strong>Lifna local dev kit</strong> below for a ready-to-run bundle</li>
                        <li>Extract the archive into an empty folder and run <code class="bg-slate-100 px-1 rounded">./lifna-local-setup.sh</code></li>
                        <li>Use <code class="bg-slate-100 px-1 rounded">ddev pull lifna</code>, <code class="bg-slate-100 px-1 rounded">ddev push lifna</code>,
                            and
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
                        <select id="token_environment_id" name="environment_id" required
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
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
                            <input type="checkbox" name="abilities[]" value="pull" checked
                                class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            Pull
                        </label>
                        <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                            <input type="checkbox" name="abilities[]" value="push" checked
                                class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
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

        </details>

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
                        <option value="site_code">Source code and tracked configuration (.tar.gz)</option>
                        <option value="full_site">Database, public files and source (.tar.gz)</option>
                    </select>
                    <p class="mt-2 text-xs text-slate-600">Private files and secrets are not included. Source archives exclude dependencies and managed
                        settings; install dependencies and configure the destination separately.</p>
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
    <x-card title="Export history" subtitle="Exports are available only to the person who requested them." padding="p-0" class="mt-8">
        @if ($exports->isEmpty())
            <x-empty-state icon="lucide:download" title="No exports yet" description="Your requested exports will appear here." />
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs text-slate-600">
                        <tr>
                            <th class="px-4 py-3">Environment</th>
                            <th class="px-4 py-3">Contents</th>
                            <th class="px-4 py-3">Requested by</th>
                            <th class="px-4 py-3">Created</th>
                            <th class="px-4 py-3">Size</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Expires</th>
                            <th class="px-4 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($exports as $export)
                            <tr>
                                <td class="px-4 py-3">{{ $export->environment?->name ?? 'Unavailable' }}</td>
                                <td class="px-4 py-3">
                                    {{ ['site_db' => 'Database', 'site_files' => 'Public files', 'site_code' => 'Source code', 'full_site' => 'Complete site', 'local_dev_kit' => 'Local development kit'][$export->type] ?? str($export->type)->headline() }}
                                </td>
                                <td class="px-4 py-3">{{ $export->user?->name ?? 'Unavailable' }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ $export->created_at->format('d M Y H:i') }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ $export->file_size ? number_format($export->file_size / 1024, 1) . ' KB' : '—' }}
                                </td>
                                <td class="px-4 py-3">{{ $export->isExpired() ? 'Expired' : ucfirst($export->stage ?? $export->status) }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ $export->expires_at?->format('d M Y H:i') ?? '—' }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <a href="{{ route('exports.show', $export) }}" class="text-purple-700 font-medium hover:underline">View</a>
                                    @if ($export->isReady())
                                        <a href="{{ $export->downloadUrl() }}" class="ml-3 text-purple-700 font-medium hover:underline">Download</a>
                                    @endif
                                    @if (!in_array($export->status, ['pending', 'processing'], true))
                                        <form method="POST" action="{{ route('exports.destroy', $export) }}" class="inline ml-3"
                                            onsubmit="return confirm('Delete this export?')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="text-red-700 font-medium hover:underline">Delete</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3">{{ $exports->links() }}</div>
        @endif
    </x-card>
</x-app-layout>
