<x-app-layout title="Download for DDEV" :currentSite="$site">
    <x-page-header title="Download for DDEV / local development" icon="lucide:download"
                   :breadcrumbs="[
                        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                        ['label' => 'Download for local'],
                   ]" />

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
                    <li>Download a database and files export using the form below</li>
                    <li>Create a local DDEV project: <code class="bg-slate-100 px-1 rounded">ddev config --project-type=drupal10</code></li>
                    <li>Import database: <code class="bg-slate-100 px-1 rounded">ddev import-db --file=db_export.sql.gz</code></li>
                    <li>Import files: extract files archive to <code class="bg-slate-100 px-1 rounded">web/sites/default/files/</code></li>
                    <li>Pull the site's Git repository and run <code class="bg-slate-100 px-1 rounded">composer install</code></li>
                    <li>Run <code class="bg-slate-100 px-1 rounded">ddev drush cr</code> and <code class="bg-slate-100 px-1 rounded">ddev drush updb -y</code></li>
                </ol>
                <p class="text-xs text-slate-500 mt-2">
                    Git repository URL: <code class="bg-slate-100 px-1 rounded">{{ $site->git_remote_url ?? '[Internal Lifna repo]' }}</code>
                </p>
            </div>
        </x-card>

        <x-card title="Prepare export">
            <form method="POST" action="{{ route('exports.store', $site->slug) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="environment_id" class="block text-sm font-medium text-slate-700 mb-1">Environment to export from</label>
                    <select id="environment_id" name="environment_id" required
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        @foreach($site->environments->where('status', 'active') as $env)
                        <option value="{{ $env->id }}">{{ $env->name }} ({{ $env->branch }})</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="type" class="block text-sm font-medium text-slate-700 mb-1">Export type</label>
                    <select id="type" name="type"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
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
