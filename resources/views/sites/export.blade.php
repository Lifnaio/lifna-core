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
    <x-page-header title="Export" subtitle="Prepare an archive for migration or local development." :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Export']]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr),360px]">
        <div class="min-w-0">
            <x-card title="Prepare export" :subtitle="'Archives are encrypted and available to download for ' . $expiryLabel . '.'">
                <form method="POST" action="{{ route('exports.store', $site->slug) }}" class="space-y-6">
                    @csrf
                    <div>
                        <label for="environment_id" class="mb-1 block text-sm font-medium text-fg-muted">Environment</label>
                        <x-lifna::select id="environment_id" name="environment_id" required class="sm:max-w-sm">
                            @foreach ($site->environments->where('status', 'active') as $env)
                                <option value="{{ $env->id }}" @selected($selectedEnvironmentId === $env->id)>{{ $env->name }} ({{ $env->branch }})</option>
                            @endforeach
                        </x-lifna::select>
                    </div>

                    <fieldset>
                        <legend class="mb-2 block text-sm font-medium text-fg-muted">What to export</legend>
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
                                        class="flex h-full items-start gap-3 rounded-card border border-line bg-surface p-4 transition-colors hover:border-accent-line peer-checked:border-accent peer-checked:bg-accent-soft/60 peer-checked:ring-1 peer-checked:ring-accent peer-focus-visible:ring-2 peer-focus-visible:ring-accent/40">
                                        <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control bg-accent-soft text-accent-fg">
                                            <iconify-icon class="text-lg" icon="{{ $type['icon'] }}"></iconify-icon>
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="flex flex-wrap items-center gap-2">
                                                <span class="text-sm font-semibold text-fg">{{ $type['label'] }}</span>
                                                <span class="font-mono text-[11px] text-fg-subtle">{{ $type['format'] }}</span>
                                                @if ($codeExportsUnavailable && $needsCode)
                                                    <x-badge class="!px-2 !py-0.5" tone="neutral">Not on Pods yet</x-badge>
                                                @elseif ($value === 'local_dev_kit')
                                                    <x-badge class="!px-2 !py-0.5"
                                                        tone="purple">{{ $disabled ? 'Requires MariaDB' : 'Recommended' }}</x-badge>
                                                @endif
                                            </span>
                                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $type['description'] }}</span>
                                        </span>
                                    </span>
                                    <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-accent-fg peer-checked:block"
                                        icon="lucide:circle-check"></iconify-icon>
                                </label>
                            @endforeach
                        </div>
                        @error('type')
                            <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                        @enderror
                        <p class="mt-3 flex items-start gap-2 text-xs text-fg-muted">
                            <iconify-icon class="mt-px flex-shrink-0 text-sm text-fg-subtle" icon="lucide:lock"></iconify-icon>
                            Private files and secrets are never included. Source archives exclude dependencies and managed settings; install dependencies and
                            configure the destination separately.
                        </p>
                    </fieldset>

                    <div class="rounded-card border border-line bg-subtle p-4" data-gdpr-notice>
                        <label class="flex items-start gap-3 text-sm">
                            <input type="checkbox" name="gdpr_acknowledged" value="1" required
                                class="mt-0.5 rounded border-line-strong text-accent-fg focus:ring-accent">
                            <span>
                                <span class="font-medium text-fg">I'll handle any personal data in this export responsibly</span>
                                <span class="mt-0.5 block text-xs text-fg-muted">Exports can include user accounts, form submissions and content. GDPR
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
                <ol class="space-y-3 text-sm text-fg-muted">
                    @foreach (['Install <a href="https://ddev.readthedocs.io" target="_blank" rel="noopener" class="font-medium text-accent-fg hover:text-accent-fg">DDEV</a> and clone the site’s repository.', 'In the project, run <code class="rounded bg-subtle px-1 text-xs">ddev add-on get lifnaio/ddev-lifna</code>.', 'Create a <strong class="font-semibold text-fg">DDEV access token</strong> below and run the command it shows.', 'Use <code class="rounded bg-subtle px-1 text-xs">ddev pull lifna</code> and <code class="rounded bg-subtle px-1 text-xs">ddev push lifna</code> to copy the database and public files.'] as $step)
                        <li class="flex gap-3">
                            <span
                                class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-accent-soft text-[11px] font-semibold text-accent-fg">{{ $loop->iteration }}</span>
                            <span class="min-w-0">{!! $step !!}</span>
                        </li>
                    @endforeach
                </ol>
                <p class="mt-4 border-t border-line pt-3 text-xs text-fg-muted">
                    A copy of production has personal data removed before it leaves Lifna: email addresses, passwords, sessions, logs and form submissions. Code
                    travels through Git, never through DDEV.
                </p>
            </x-card>

            @if ($liveEnvironment)
                @php $uploadsOpen = $liveEnvironment->acceptsDataUploads(); @endphp
                <x-card title="Uploads to production" data-upload-window>
                    <x-slot name="action">
                        <x-badge :tone="$uploadsOpen ? 'warning' : 'neutral'">{{ $uploadsOpen ? 'Allowed' : 'Off' }}</x-badge>
                    </x-slot>
                    <p class="text-sm text-fg-muted">
                        @if ($uploadsOpen)
                            <code class="text-xs">ddev push lifna</code> can replace the database and public files of {{ $liveEnvironment->name }} until
                            {{ $liveEnvironment->data_uploads_allowed_until->format('H:i T') }}. Lifna takes a backup first and puts it back if the site
                            doesn’t work.
                        @else
                            Nobody can replace the live site’s data from DDEV. Allow it for an hour when you are moving a site in.
                        @endif
                    </p>
                    @can('delete', $site)
                        <form method="POST" action="{{ route('environments.data-uploads.store', [$site->slug, $liveEnvironment->id]) }}" class="mt-4">
                            @csrf
                            @if ($uploadsOpen)
                                @method('DELETE')
                            @endif
                            <x-button variant="secondary"
                                class="w-full justify-center">{{ $uploadsOpen ? 'Turn uploads off' : 'Allow uploads for an hour' }}</x-button>
                        </form>
                    @else
                        <p class="mt-3 text-xs text-fg-muted">Ask the site’s owner to change this.</p>
                    @endcan
                </x-card>
            @endif

            <details class="group overflow-hidden rounded-card border border-line bg-surface" data-ddev-token @if (session('local_access_token') || $errors->has('name') || $errors->has('abilities')) open @endif>
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 [&::-webkit-details-marker]:hidden">
                    <div class="flex items-start gap-3">
                        <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control bg-subtle text-fg-muted">
                            <iconify-icon class="text-lg" icon="lucide:key-round"></iconify-icon>
                        </span>
                        <div>
                            <h3 class="text-base font-semibold text-fg">DDEV access token</h3>
                            <p class="mt-0.5 text-sm text-fg-muted">Lets <code class="text-xs">ddev lifna</code> pull, push and pause.</p>
                        </div>
                    </div>
                    <iconify-icon class="text-lg text-fg-subtle transition-transform group-open:rotate-180" icon="lucide:chevron-down"></iconify-icon>
                </summary>
                <div class="border-t border-line px-5 py-4">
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
                                ' --base-url=' .
                                $baseUrl .
                                ($isTrustedBaseUrl ? '' : ' --dev');
                        @endphp
                        <div class="rounded-card border border-success-line bg-success-soft p-4 text-sm text-success-fg mb-4">
                            <p class="font-semibold">Token for
                                {{ $localAccessToken['scope'] ?? $localAccessToken['site_slug'] . '/' . $localAccessToken['environment_slug'] }}</p>
                            <p class="mt-2 text-xs text-success-fg">Copy this token now; Lifna only shows it once. Paste it when <code>ddev lifna
                                    connect</code>
                                prompts for <code>LIFNA_TOKEN</code>.</p>
                            <x-lifna::log-viewer class="mt-3" :log="$localAccessToken['plain']" source="LIFNA_TOKEN" :compact="true" />
                            <p class="mt-3 text-xs text-success-fg">Then run this from your DDEV project:</p>
                            <x-lifna::log-viewer class="mt-2" :log="$connectCommand" source="Your DDEV project" :compact="true" />
                            <p class="mt-2 text-xs text-success-fg">Expires {{ $localAccessToken['expires_at'] }}.</p>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('sites.local-access-tokens.store', $site->slug) }}" class="space-y-4">
                        @csrf
                        <div>
                            <label for="token_environment_id" class="block text-sm font-medium text-fg-muted mb-1">Linked Lifna environment</label>
                            <x-lifna::select id="token_environment_id" name="environment_id" required>
                                @foreach ($site->environments as $env)
                                    <option value="{{ $env->id }}" @selected($selectedEnvironmentId === $env->id)>{{ $env->name }} ({{ $env->slug }})</option>
                                @endforeach
                            </x-lifna::select>
                        </div>

                        <div>
                            <label for="token_name" class="block text-sm font-medium text-fg-muted mb-1">Token name</label>
                            <x-lifna::input id="token_name" name="name" type="text" value="DDEV local" />
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <label class="flex items-center gap-2 rounded-control border border-line px-3 py-2 text-sm text-fg-muted">
                                <input type="checkbox" name="abilities[]" value="pull" checked
                                    class="rounded border-line-control text-accent-fg focus:ring-accent">
                                Pull
                            </label>
                            <label class="flex items-center gap-2 rounded-control border border-line px-3 py-2 text-sm text-fg-muted">
                                <input type="checkbox" name="abilities[]" value="push" checked
                                    class="rounded border-line-control text-accent-fg focus:ring-accent">
                                Push
                            </label>
                            <label class="flex items-center gap-2 rounded-control border border-line px-3 py-2 text-sm text-fg-muted">
                                <input type="checkbox" name="abilities[]" value="lifecycle" checked
                                    class="rounded border-line-control text-accent-fg focus:ring-accent">
                                Spinup / pause
                            </label>
                        </div>

                        <input type="hidden" name="expires_in_days" value="90">

                        <x-button variant="secondary" iconRight="lucide:key-round" class="w-full justify-center">Create DDEV token</x-button>
                    </form>

                    @if ($accessTokens->isNotEmpty())
                        <div class="mt-5 border-t border-line pt-4" data-ddev-tokens>
                            <h4 class="text-sm font-semibold text-fg">Active tokens</h4>
                            <ul class="mt-2 divide-y divide-line">
                                @foreach ($accessTokens as $token)
                                    <li class="flex items-start justify-between gap-3 py-3">
                                        <div class="min-w-0 text-xs text-fg-muted">
                                            <p class="break-words text-sm font-medium text-fg">{{ $token->name }}</p>
                                            <p>{{ $token->environment?->name ?? 'All environments' }} · {{ implode(', ', $token->abilities ?? []) }}</p>
                                            <p>{{ $token->user?->name ?? 'Former member' }} ·
                                                {{ $token->last_used_at ? 'used ' . $token->last_used_at->diffForHumans() : 'never used' }}</p>
                                            @if ($token->expires_at)
                                                <p>Expires {{ $token->expires_at->format('j M Y') }}</p>
                                            @endif
                                        </div>
                                        <form method="POST" action="{{ route('sites.local-access-tokens.destroy', [$site->slug, $token]) }}"
                                            data-confirm="DDEV projects using this token stop working straight away." data-confirm-title="Revoke this token?"
                                            data-confirm-label="Revoke">
                                            @csrf @method('DELETE')
                                            <x-button size="sm" variant="ghost" aria-label="Revoke {{ $token->name }}">Revoke</x-button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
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
                    <thead class="border-y border-line bg-subtle text-xs font-medium text-fg-muted">
                        <tr>
                            <th class="px-5 py-2.5 font-medium">Export</th>
                            <th class="px-5 py-2.5 font-medium">Created</th>
                            <th class="px-5 py-2.5 text-right font-medium">Size</th>
                            <th class="px-5 py-2.5 font-medium">Status</th>
                            <th class="px-5 py-2.5 font-medium">Expires</th>
                            <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($exports as $export)
                            @php
                                $expired = $export->isExpired();
                                $inProgress = !$expired && in_array($export->status, ['pending', 'processing'], true);
                                $typeIcon = $exportTypes[$export->type]['icon'] ?? 'lucide:archive';
                            @endphp
                            <tr class="{{ $expired ? 'text-fg-subtle' : 'text-fg-muted' }}" data-export-row="{{ $export->id }}">
                                <td class="px-5 py-3">
                                    <div class="flex items-center gap-3">
                                        <span
                                            class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-control {{ $expired ? 'bg-subtle text-fg-subtle' : 'bg-accent-soft text-accent-fg' }}">
                                            <iconify-icon class="text-base" icon="{{ $typeIcon }}"></iconify-icon>
                                        </span>
                                        <div class="min-w-0">
                                            <p class="font-medium {{ $expired ? 'text-fg-muted' : 'text-fg' }}">{{ $export->typeLabel() }}</p>
                                            <p class="text-xs text-fg-subtle">{{ $export->environment?->name ?? 'Unavailable' }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3" title="{{ $export->created_at->format('d M Y H:i') }}">
                                    {{ $export->created_at->format('j M Y, H:i') }}</td>
                                <td class="whitespace-nowrap px-5 py-3 text-right tabular-nums">{{ $export->formattedFileSize() ?? '—' }}</td>
                                <td class="px-5 py-3">
                                    <x-badge :tone="$export->statusTone()" :pulse="$inProgress">{{ ucfirst($export->displayStatus()) }}</x-badge>
                                    @if ($export->status === 'failed' && $export->failure_reason)
                                        <p class="mt-1 max-w-xs break-words text-xs text-danger-fg" data-export-failure>{{ $export->failure_reason }}</p>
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
                                                data-confirm="The download is removed. You can make a new export at any time."
                                                data-confirm-title="Delete this export?" data-confirm-label="Delete">
                                                @csrf @method('DELETE')
                                                <button type="submit" title="Delete export" aria-label="Delete export"
                                                    class="flex h-8 w-8 items-center justify-center rounded-control text-fg-subtle transition-colors hover:bg-danger-soft hover:text-danger-fg">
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
                <div class="border-t border-line px-5 py-3">{{ $exports->links() }}</div>
            @endif
        @endif
    </x-card>
</x-app-layout>
