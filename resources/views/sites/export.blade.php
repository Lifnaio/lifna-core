@php
    $selectedEnvironmentId = (int) old('environment_id', $selectedEnvironment?->id ?? 0);
    $supportsLocalDevKit = $site->usesMariadb();
    $expiryHours = (int) config('lifna.export_expiry_hours', 168);
    $expiryLabel = $expiryHours % 24 === 0 ? trans_choice(':count day|:count days', $expiryHours / 24) : trans_choice(':count hour|:count hours', $expiryHours);
    $codeExportsUnavailable ??= false;
    $selectedType = old('type', $codeExportsUnavailable ? 'site_db' : ($supportsLocalDevKit ? 'local_dev_kit' : 'full_site'));
    $exportTypes = [
        'local_dev_kit' => [
            'label' => 'Lifna local dev kit',
            'icon' => 'lucide:laptop',
            'format' => '.tar.gz',
            'description' => 'Ready-to-run DDEV project with database, files, code and Claude context.',
        ],
        'full_site' => [
            'label' => 'Complete site',
            'icon' => 'lucide:package',
            'format' => '.tar.gz',
            'description' => 'Database, public files and source code in one archive.',
        ],
        'site_db' => [
            'label' => 'Database only',
            'icon' => 'lucide:database',
            'format' => '.sql.gz',
            'description' => 'A compressed SQL dump of the environment database.',
        ],
        'site_files' => [
            'label' => 'Public files only',
            'icon' => 'lucide:images',
            'format' => '.tar.gz',
            'description' => 'Uploaded public files from sites/default/files.',
        ],
        'site_code' => [
            'label' => 'Source code',
            'icon' => 'lucide:file-code-2',
            'format' => '.tar.gz',
            'description' => 'Tracked code and configuration, without dependencies.',
        ],
    ];
@endphp

<x-app-layout title="Export" :currentSite="$site">
    <x-page-header title="Export" subtitle="Prepare an archive for migration or local development." icon="lucide:download" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Export']]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr),360px]">
        <div class="min-w-0">
            <x-card title="Prepare export" :subtitle="'Archives are encrypted and available to download for ' . $expiryLabel . '.'">
                <form method="POST" action="{{ route('exports.store', $site->slug) }}" class="space-y-6">
                    @csrf
                    <div>
                        <label for="environment_id" class="mb-1 block text-sm font-medium text-slate-700">Environment</label>
                        <select id="environment_id" name="environment_id" required
                            class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700 sm:max-w-sm">
                            @foreach ($site->environments->where('status', 'active') as $env)
                                <option value="{{ $env->id }}" @selected($selectedEnvironmentId === $env->id)>{{ $env->name }} ({{ $env->branch }})</option>
                            @endforeach
                        </select>
                    </div>

                    <fieldset>
                        <legend class="mb-2 block text-sm font-medium text-slate-700">What to export</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            @foreach ($exportTypes as $value => $type)
                                @php
                                    $needsCode = !in_array($value, ['site_db', 'site_files'], true);
                                    $disabled = ($value === 'local_dev_kit' && !$supportsLocalDevKit) || ($codeExportsUnavailable && $needsCode);
                                @endphp
                                <label
                                    class="{{ $loop->first ? 'sm:col-span-2' : '' }} {{ $disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer' }} relative block"
                                    data-export-type="{{ $value }}">
                                    <input type="radio" name="type" value="{{ $value }}" class="peer sr-only" @checked($selectedType === $value)
                                        @disabled($disabled)>
                                    <span
                                        class="flex h-full items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 transition-colors hover:border-purple-300 peer-checked:border-purple-500 peer-checked:bg-purple-50/60 peer-checked:ring-1 peer-checked:ring-purple-500 peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500/40">
                                        <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-100 text-purple-700">
                                            <iconify-icon class="text-lg" icon="{{ $type['icon'] }}"></iconify-icon>
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="flex flex-wrap items-center gap-2">
                                                <span class="text-sm font-semibold text-slate-900">{{ $type['label'] }}</span>
                                                <span class="font-mono text-[11px] text-slate-400">{{ $type['format'] }}</span>
                                                @if ($codeExportsUnavailable && $needsCode)
                                                    <x-badge class="!px-2 !py-0.5" tone="neutral">Not on Pods yet</x-badge>
                                                @elseif ($value === 'local_dev_kit')
                                                    <x-badge class="!px-2 !py-0.5"
                                                        tone="purple">{{ $disabled ? 'Requires MariaDB' : 'Recommended' }}</x-badge>
                                                @endif
                                            </span>
                                            <span class="mt-0.5 block text-xs text-slate-500">{{ $type['description'] }}</span>
                                        </span>
                                    </span>
                                    <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-purple-600 peer-checked:block"
                                        icon="lucide:circle-check"></iconify-icon>
                                </label>
                            @endforeach
                        </div>
                        @error('type')
                            <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                        <p class="mt-3 flex items-start gap-2 text-xs text-slate-500">
                            <iconify-icon class="mt-px flex-shrink-0 text-sm text-slate-400" icon="lucide:lock"></iconify-icon>
                            Private files and secrets are never included. Source archives exclude dependencies and managed settings; install dependencies and
                            configure the destination separately.
                        </p>
                    </fieldset>

                    <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-4" data-gdpr-notice>
                        <label class="flex items-start gap-3 text-sm">
                            <input type="checkbox" name="gdpr_acknowledged" value="1" required
                                class="mt-0.5 rounded border-amber-300 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="font-medium text-amber-950">I'll handle any personal data in this export responsibly</span>
                                <span class="mt-0.5 block text-xs text-amber-800">Exports can include user accounts, form submissions and content. GDPR
                                    reminder:
                                    you need a lawful basis to move this data to your machine.</span>
                            </span>
                        </label>
                    </div>

                    <div class="flex justify-end">
                        <x-button variant="primary" iconRight="lucide:download" class="w-full justify-center sm:w-auto">Prepare export</x-button>
                    </div>
                </form>
            </x-card>
        </div>

        <aside class="min-w-0 space-y-5">
            <x-card title="Local development with DDEV" subtitle="Pull this site into a local DDEV project.">
                <ol class="space-y-3 text-sm text-slate-700">
                    @foreach (['Install <a href="https://ddev.readthedocs.io" target="_blank" rel="noopener" class="font-medium text-purple-700 hover:text-purple-900">DDEV</a> on your machine.', 'Prepare a <strong class="font-semibold text-slate-900">Local dev kit</strong> export.', 'Extract it into an empty folder and run <code class="rounded bg-slate-100 px-1 text-xs">./lifna-local-setup.sh</code>.', 'Use <code class="rounded bg-slate-100 px-1 text-xs">ddev pull lifna</code> and <code class="rounded bg-slate-100 px-1 text-xs">ddev push lifna</code> to sync.'] as $step)
                        <li class="flex gap-3">
                            <span
                                class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-purple-100 text-[11px] font-semibold text-purple-700">{{ $loop->iteration }}</span>
                            <span class="min-w-0">{!! $step !!}</span>
                        </li>
                    @endforeach
                </ol>
                <p class="mt-4 border-t border-slate-100 pt-3 text-xs text-slate-500">
                    The kit includes <code>.ddev/config.yaml</code>, <code>.ddev/providers/lifna.yaml</code>, <code>CLAUDE.md</code> and <code>AGENTS.md</code>.
                    Git remote: <code class="break-all">{{ $site->git_remote_url ?? '[Internal Lifna repo]' }}</code>
                </p>
            </x-card>

            <details class="group overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm shadow-slate-200/50" data-ddev-token
                @if (session('local_access_token') || $errors->has('name') || $errors->has('abilities')) open @endif>
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 [&::-webkit-details-marker]:hidden">
                    <div class="flex items-start gap-3">
                        <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-600">
                            <iconify-icon class="text-lg" icon="lucide:key-round"></iconify-icon>
                        </span>
                        <div>
                            <h3 class="text-base font-semibold text-slate-900">DDEV access token</h3>
                            <p class="mt-0.5 text-sm text-slate-500">Lets <code class="text-xs">ddev lifna</code> pull, push and pause.</p>
                        </div>
                    </div>
                    <iconify-icon class="text-lg text-slate-400 transition-transform group-open:rotate-180" icon="lucide:chevron-down"></iconify-icon>
                </summary>
                <div class="border-t border-slate-100 px-5 py-4">
                    @if (session('local_access_token'))
                        @php
                            $localAccessToken = session('local_access_token');
                            $baseUrl = rtrim(config('app.url'), '/');
                            $isTrustedBaseUrl = in_array($baseUrl, ['https://app.lifna.io', 'https://app.lifna.com'], true);
                            $connectCommand =
                                'ddev lifna connect --site=' .
                                $localAccessToken['site_slug'] .
                                ' --environment=' .
                                $localAccessToken['environment_slug'] .
                                ($isTrustedBaseUrl ? '' : ' --base-url=' . $baseUrl . ' --dev');
                        @endphp
                        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950 mb-4">
                            <p class="font-semibold">Token for
                                {{ $localAccessToken['scope'] ?? $localAccessToken['site_slug'] . '/' . $localAccessToken['environment_slug'] }}</p>
                            <p class="mt-2 text-xs text-emerald-800">Copy this token now; Lifna only shows it once. Paste it when <code>ddev lifna
                                    connect</code>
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
                </div>
            </details>
        </aside>
    </div>

    <x-card title="Export history" subtitle="Only you can see and download the exports you requested." padding="p-0" class="mt-6">
        @if ($exports->isEmpty())
            <x-empty-state icon="lucide:download" title="No exports yet" description="Your requested exports will appear here." />
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="border-y border-slate-100 bg-slate-50 text-xs font-medium text-slate-500">
                        <tr>
                            <th class="px-5 py-2.5 font-medium">Export</th>
                            <th class="px-5 py-2.5 font-medium">Created</th>
                            <th class="px-5 py-2.5 text-right font-medium">Size</th>
                            <th class="px-5 py-2.5 font-medium">Status</th>
                            <th class="px-5 py-2.5 font-medium">Expires</th>
                            <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($exports as $export)
                            @php
                                $expired = $export->isExpired();
                                $inProgress = !$expired && in_array($export->status, ['pending', 'processing'], true);
                                $typeIcon = $exportTypes[$export->type]['icon'] ?? 'lucide:archive';
                            @endphp
                            <tr class="{{ $expired ? 'text-slate-400' : 'text-slate-700' }}" data-export-row="{{ $export->id }}">
                                <td class="px-5 py-3">
                                    <div class="flex items-center gap-3">
                                        <span
                                            class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg {{ $expired ? 'bg-slate-100 text-slate-400' : 'bg-purple-50 text-purple-700' }}">
                                            <iconify-icon class="text-base" icon="{{ $typeIcon }}"></iconify-icon>
                                        </span>
                                        <div class="min-w-0">
                                            <p class="font-medium {{ $expired ? 'text-slate-500' : 'text-slate-900' }}">{{ $export->typeLabel() }}</p>
                                            <p class="text-xs text-slate-400">{{ $export->environment?->name ?? 'Unavailable' }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3" title="{{ $export->created_at->format('d M Y H:i') }}">
                                    {{ $export->created_at->format('j M Y, H:i') }}</td>
                                <td class="whitespace-nowrap px-5 py-3 text-right tabular-nums">{{ $export->formattedFileSize() ?? '—' }}</td>
                                <td class="px-5 py-3">
                                    <x-badge :tone="$export->statusTone()" :pulse="$inProgress">{{ ucfirst($export->displayStatus()) }}</x-badge>
                                    @if ($export->status === 'failed' && $export->failure_reason)
                                        <p class="mt-1 max-w-xs break-words text-xs text-red-700" data-export-failure>{{ $export->failure_reason }}</p>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-5 py-3" title="{{ $export->expires_at?->format('d M Y H:i') }}">
                                    @if (!$export->expires_at)
                                        —
                                    @elseif ($expired)
                                        {{ $export->expires_at->format('j M Y') }}
                                    @else
                                        {{ $export->expires_at->diffForHumans() }}
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-5 py-3">
                                    <div class="flex items-center justify-end gap-1">
                                        @if ($export->isReady())
                                            <x-button size="sm" variant="secondary" icon="lucide:download" :href="$export->downloadUrl()">Download</x-button>
                                        @elseif (!$expired)
                                            <x-button size="sm" variant="ghost" :href="route('exports.show', $export)">View</x-button>
                                        @endif
                                        @if (!in_array($export->status, ['pending', 'processing'], true))
                                            <form method="POST" action="{{ route('exports.destroy', $export) }}"
                                                onsubmit="return confirm('Delete this export?')">
                                                @csrf @method('DELETE')
                                                <button type="submit" title="Delete export" aria-label="Delete export"
                                                    class="flex h-8 w-8 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-red-50 hover:text-red-700">
                                                    <iconify-icon class="text-base" icon="lucide:trash-2"></iconify-icon>
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($exports->hasPages())
                <div class="border-t border-slate-100 px-5 py-3">{{ $exports->links() }}</div>
            @endif
        @endif
    </x-card>
</x-app-layout>
