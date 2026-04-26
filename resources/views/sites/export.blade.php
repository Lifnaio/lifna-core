<x-app-layout title="Download for DDEV">
    <div class="max-w-2xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <span>Download for local development</span>
        </div>
        <h1 class="text-2xl font-bold text-gray-900">Download for DDEV / local development</h1>

        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-yellow-900 mb-2">⚠ GDPR reminder</h3>
            <p class="text-sm text-yellow-800">
                This download may contain personal data from your site's database, including user accounts, form submissions, and other content. By downloading, you confirm you have a lawful basis to transfer this data to your local machine and that you will handle it in accordance with your data protection obligations.
            </p>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h2 class="text-base font-semibold text-gray-900 mb-4">Local development setup instructions</h2>
            <div class="prose prose-sm prose-gray max-w-none">
                <ol>
                    <li>Install <a href="https://ddev.readthedocs.io" target="_blank">DDEV</a> on your machine</li>
                    <li>Download a database and files export using the form below</li>
                    <li>Create a local DDEV project: <code>ddev config --project-type=drupal10</code></li>
                    <li>Import database: <code>ddev import-db --file=db_export.sql.gz</code></li>
                    <li>Import files: extract files archive to <code>web/sites/default/files/</code></li>
                    <li>Pull the site's Git repository and run <code>composer install</code></li>
                    <li>Run <code>ddev drush cr</code> and <code>ddev drush updb -y</code></li>
                </ol>
                <p class="text-xs text-gray-500">Git repository URL: <code>{{ $site->git_remote_url ?? '[No remote URL — internal Lifna repo]' }}</code></p>
            </div>
        </div>

        <form method="POST" action="{{ route('exports.store', $site->slug) }}" class="bg-white rounded-xl border border-gray-200 p-6 space-y-5">
            @csrf

            <div>
                <label for="environment_id" class="block text-sm font-medium text-gray-700 mb-1">Environment to export from</label>
                <select id="environment_id" name="environment_id" required class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                    @foreach($site->environments->where('status', 'active') as $env)
                    <option value="{{ $env->id }}">{{ $env->name }} ({{ $env->branch }})</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="type" class="block text-sm font-medium text-gray-700 mb-1">Export type</label>
                <select id="type" name="type" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                    <option value="site_db">Database only (.sql.gz)</option>
                    <option value="site_files">Uploaded files only (.tar.gz)</option>
                    <option value="site_code">Code only — composer.json + custom modules/themes (.tar.gz)</option>
                    <option value="full_site">Everything — database + files + code (.tar.gz)</option>
                </select>
            </div>

            <label class="flex items-start gap-3">
                <input type="checkbox" name="gdpr_acknowledged" value="1" required class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                <span class="text-sm text-gray-700">I acknowledge this export may contain personal data and confirm I will handle it responsibly</span>
            </label>

            <button type="submit" class="w-full py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                Prepare export
            </button>
        </form>
    </div>
</x-app-layout>
