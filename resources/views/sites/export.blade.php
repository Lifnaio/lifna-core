@php
    $environmentName = $selectedEnvironment ? app(\App\Services\SiteOverview::class)->environmentLabel($selectedEnvironment) : null;
    $exportable = $selectedEnvironment?->status === 'active';
    $supportsLocalDevKit = $site->usesMariadb();
    $expiryHours = (int) config('lifna.export_expiry_hours', 168);
    $expiryLabel = $expiryHours % 24 === 0 ? trans_choice(':count day|:count days', $expiryHours / 24) : trans_choice(':count hour|:count hours', $expiryHours);
    $selectedType = old('type', $codeExportsUnavailable ? 'site_db' : 'full_site');
    $exportTypes = [
        'full_site' => [
            'label' => 'Complete site',
            'icon' => 'lucide:package',
            'format' => '.tar.gz',
            'description' => 'The database, public files and code in one archive.',
        ],
        'local_dev_kit' => [
            'label' => 'Local dev kit',
            'icon' => 'lucide:laptop',
            'format' => '.tar.gz',
            'description' =>
                'The complete site as a DDEV project, with a script that sets it up.' .
                ($liveEnvironment ? ' Common personal data is removed from copies of Production.' : ''),
        ],
        'site_db' => [
            'label' => 'Database',
            'icon' => 'lucide:database',
            'format' => $site->usesMariadb() ? '.sql.gz' : '.sqlite.gz',
            'description' => 'A compressed copy of the database.',
        ],
        'site_files' => [
            'label' => 'Public files',
            'icon' => 'lucide:images',
            'format' => '.tar.gz',
            'description' => 'Everything uploaded to sites/default/files.',
        ],
        'site_code' => [
            'label' => 'Code',
            'icon' => 'lucide:file-code-2',
            'format' => '.tar.gz',
            'description' => 'The codebase and its configuration, without Composer’s vendor folder.',
        ],
    ];
    // A variable, because the formatter would indent the second line inside the code block.
    $installCommands = "ddev add-on get lifnaio/ddev-lifna\nddev restart";
    $newToken = session('local_access_token');
    // Coming back from the token form always lands on the tab the form is on.
    $activeTab = request('tab') === 'ddev' || $newToken || $errors->has('name') || $errors->has('abilities') ? 'ddev' : 'download';
    $tabLink = fn(string $tab) => route(
        'exports.create',
        array_filter([$site->slug, 'tab' => $tab === 'ddev' ? 'ddev' : null, 'env' => $selectedEnvironment?->slug]),
    );
@endphp

<x-app-layout title="Export" :currentSite="$site">
    <x-lifna::page-header title="Export" subtitle="Download a copy of the site, or connect DDEV to work on it on your own computer." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Export'],
    ]" />

    <x-lifna::tabs label="Export sections" class="mb-6">
        <x-lifna::tab :href="$tabLink('download')" :active="$activeTab === 'download'" icon="lucide:download">Download a copy</x-lifna::tab>
        <x-lifna::tab :href="$tabLink('ddev')" :active="$activeTab === 'ddev'" icon="lucide:laptop">Work locally with DDEV</x-lifna::tab>
    </x-lifna::tabs>

    @if ($selectedEnvironment)
        <x-partials.environment-picker :environments="$environments" :env="$selectedEnvironment" :keep="$activeTab === 'ddev' ? ['tab' => 'ddev'] : []" />
    @endif

    <div data-export-panel="download" @class([
        'grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]',
        'hidden' => $activeTab !== 'download',
    ])>
        <div class="min-w-0 space-y-6">
            <x-lifna::card :title="$environmentName ? 'Export ' . $environmentName : 'New export'" :level="2" data-export-target="{{ $selectedEnvironment?->slug }}">
                <form method="POST" action="{{ route('exports.store', $site->slug) }}">
                    @csrf
                    <div class="space-y-5">
                        <input type="hidden" name="environment_id" value="{{ $selectedEnvironment?->id }}">
                        @error('environment_id')
                            <p class="text-sm text-danger-fg" role="alert">{{ $message }}</p>
                        @enderror
                        @if ($selectedEnvironment && !$exportable)
                            <x-lifna::alert tone="warning" :live="false" title="{{ $environmentName }} can’t be exported right now">It has to be running
                                first.
                                Nothing is exported from another environment instead.</x-lifna::alert>
                        @endif

                        <fieldset>
                            <legend class="mb-1.5 text-sm font-medium text-fg">What to include</legend>
                            <div class="divide-y divide-line overflow-hidden rounded-control border border-line-control">
                                @foreach ($exportTypes as $value => $type)
                                    @php
                                        $unavailable = match (true) {
                                            $value === 'local_dev_kit' && !$supportsLocalDevKit => 'Needs MariaDB',
                                            $codeExportsUnavailable && !in_array($value, ['site_db', 'site_files'], true) => 'Waiting for a server update',
                                            default => null,
                                        };
                                    @endphp
                                    <label
                                        class="flex cursor-pointer items-start gap-3 bg-surface px-3 py-3 transition-colors hover:bg-subtle has-[:checked]:bg-subtle has-[:disabled]:cursor-not-allowed has-[:disabled]:bg-surface has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-2 has-[:focus-visible]:outline-accent"
                                        data-export-type="{{ $value }}">
                                        <input type="radio" name="type" value="{{ $value }}" required @checked($selectedType === $value && $unavailable === null)
                                            @disabled($unavailable !== null)
                                            class="mt-0.5 h-4 w-4 flex-shrink-0 border-line-control text-fg focus:ring-0 focus:ring-offset-0 disabled:opacity-60">
                                        <span class="min-w-0 flex-1">
                                            <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-medium text-fg">
                                                <iconify-icon icon="{{ $type['icon'] }}" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                                                {{ $type['label'] }}
                                                @if ($unavailable)
                                                    <x-lifna::badge>{{ $unavailable }}</x-lifna::badge>
                                                @endif
                                            </span>
                                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $type['description'] }}</span>
                                        </span>
                                        <span class="mt-0.5 hidden flex-shrink-0 font-mono text-xs text-fg-muted sm:block">{{ $type['format'] }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('type')
                                <p class="mt-1.5 text-sm text-danger-fg" role="alert">{{ $message }}</p>
                            @enderror
                        </fieldset>

                        <div data-gdpr-notice>
                            <x-lifna::checkbox id="gdpr_acknowledged" name="gdpr_acknowledged" value="1" required
                                label="I’ll look after any personal data in this export"
                                description="Exports can hold user accounts, form submissions and orders, so you need a lawful reason to download them." />
                            @error('gdpr_acknowledged')
                                <p class="mt-1 text-sm text-danger-fg" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <x-lifna::button icon="lucide:download" class="w-full sm:w-auto" :disabled="!$exportable">Prepare export of
                            {{ $environmentName ?? 'this site' }}</x-lifna::button>
                    </div>
                </form>
            </x-lifna::card>

            <section aria-labelledby="export-history">
                <div class="mb-3">
                    <h2 id="export-history" class="text-sm font-semibold text-fg">Export history</h2>
                    <p class="text-sm text-fg-muted">Only you can see and download the exports you asked for.</p>
                </div>
                @if ($exports->isEmpty())
                    <div class="rounded-card border border-line bg-surface">
                        <x-lifna::empty-state icon="lucide:download" title="No exports yet" description="Exports you prepare appear here." />
                    </div>
                @else
                    <x-lifna::table caption="Exports you asked for">
                        <thead class="border-b border-line text-left text-xs text-fg-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2.5 font-medium">Export</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Size</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Expires</th>
                                <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($exports as $export)
                                @php
                                    $expired = $export->isExpired();
                                    $inProgress = !$expired && in_array($export->status, ['pending', 'processing'], true);
                                @endphp
                                <tr data-export-row="{{ $export->id }}">
                                    <td data-primary class="px-4 py-3">
                                        <span class="{{ $expired ? 'text-fg-muted' : 'text-fg' }} font-medium">{{ $export->typeLabel() }}</span>
                                        <span
                                            class="mt-0.5 block text-xs text-fg-muted">{{ $export->environment ? app(\App\Services\SiteOverview::class)->environmentLabel($export->environment) : 'Deleted environment' }},
                                            {{ $export->created_at->format('j M Y, H:i') }}</span>
                                        @if ($export->status === 'failed' && $export->failure_reason)
                                            <span class="mt-1 block max-w-md break-words text-xs text-danger-fg"
                                                data-export-failure>{{ $export->failure_reason }}</span>
                                        @endif
                                    </td>
                                    <td data-label="Status" class="px-4 py-3">
                                        <x-lifna::badge :tone="$export->statusTone()" :pulse="$inProgress">{{ ucfirst($export->displayStatus()) }}</x-lifna::badge>
                                    </td>
                                    <td data-label="Size" class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ $export->formattedFileSize() ?? '–' }}</td>
                                    <td data-label="Expires" class="whitespace-nowrap px-4 py-3 text-fg-muted"
                                        title="{{ $export->expires_at?->format('d M Y H:i') }}">
                                        {{ $export->expires_at ? ($expired ? $export->expires_at->format('j M Y') : $export->expires_at->diffForHumans()) : '–' }}
                                    </td>
                                    <td data-actions class="whitespace-nowrap px-4 py-3">
                                        <div class="flex items-center gap-1 sm:justify-end">
                                            @if ($export->isReady())
                                                <x-lifna::button size="sm" variant="secondary" icon="lucide:download"
                                                    :href="$export->downloadUrl()">Download</x-lifna::button>
                                            @elseif (!$expired)
                                                <x-lifna::button size="sm" variant="ghost" :href="route('exports.show', $export)">View</x-lifna::button>
                                            @endif
                                            @if (!in_array($export->status, ['pending', 'processing'], true))
                                                <form method="POST" action="{{ route('exports.destroy', $export) }}"
                                                    data-confirm="The download is removed. You can make a new export at any time."
                                                    data-confirm-title="Delete this export?" data-confirm-label="Delete">
                                                    @csrf @method('DELETE')
                                                    <x-lifna::button size="sm" variant="ghost" icon="lucide:trash-2" label="Delete export" />
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                    <div class="mt-4">{{ $exports->links() }}</div>
                @endif
            </section>
        </div>

        <aside class="min-w-0 space-y-6" aria-label="About exports">
            <x-lifna::card title="How exports are kept" :level="2">
                <p class="text-fg-muted">Lifna emails you when an export is ready. It is stored encrypted and deleted after {{ $expiryLabel }}.</p>
            </x-lifna::card>
            <x-lifna::card title="What is left out" :level="2">
                <p class="text-fg-muted">Private files, settings files, <code class="font-mono text-xs">.env</code> files and keys are never included. Run
                    <code class="font-mono text-xs">composer install</code> to put the vendor folder back.
                </p>
            </x-lifna::card>
            @if ($liveEnvironment)
                <x-lifna::card title="Need a copy with less personal data?" :level="2">
                    <p class="text-fg-muted">Choose <strong class="font-medium text-fg">Local dev kit</strong> or <x-lifna::link :href="$tabLink('ddev')">pull
                            Production with DDEV</x-lifna::link> to have account emails, passwords and form submissions removed first. Other fields, such as
                        orders, stay. Complete site and Database keep everything.</p>
                </x-lifna::card>
            @endif
        </aside>
    </div>

    <div data-export-panel="ddev" @class([
        'grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]',
        'hidden' => $activeTab !== 'ddev',
    ])>
        <div class="min-w-0 space-y-6">
            @if ($newToken)
                @php
                    $baseUrl = rtrim(config('app.url'), '/');
                    // The addresses the add-on accepts without --dev.
                    $isTrustedBaseUrl = in_array($baseUrl, ['https://cloud.lifna.io', 'https://app.lifna.io', 'https://app.lifna.com'], true);
                    $connectCommand =
                        'ddev lifna connect --site=' .
                        $newToken['site_slug'] .
                        ' --environment=' .
                        $newToken['environment_slug'] .
                        ' --base-url=' .
                        $baseUrl .
                        ($isTrustedBaseUrl ? '' : ' --dev');
                @endphp
                <x-lifna::alert tone="success"
                    title="Token created for {{ $newToken['scope'] ?? $newToken['site_slug'] . '/' . $newToken['environment_slug'] }}" data-new-token>
                    <p>Copy this token now; Lifna only shows it once. It expires {{ $newToken['expires_at'] }}.</p>
                    <x-lifna::log-viewer class="mt-3" :log="$newToken['plain']" source="LIFNA_TOKEN" :compact="true" />
                    <p class="mt-3">Run this in your DDEV project and paste the token when it asks:</p>
                    <x-lifna::log-viewer class="mt-2" :log="$connectCommand" source="Your DDEV project" :compact="true" />
                </x-lifna::alert>
            @endif

            <x-lifna::card title="Connect a project" :level="2">
                <ol class="space-y-5 text-sm">
                    <li class="flex gap-3">
                        <span
                            class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border border-line-strong text-2xs font-semibold text-fg-muted"
                            aria-hidden="true">1</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-fg"><x-lifna::link href="https://ddev.com/get-started/" target="_blank" rel="noopener">Install
                                    DDEV</x-lifna::link> if you don’t have it, clone the site’s repository and add Lifna to it.</p>
                            <x-lifna::code-block language="In your project" class="mt-2">{{ $installCommands }}</x-lifna::code-block>
                        </div>
                    </li>
                    <li class="flex gap-3">
                        <span
                            class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border border-line-strong text-2xs font-semibold text-fg-muted"
                            aria-hidden="true">2</span>
                        <div class="min-w-0 flex-1">
                            <h3 class="font-normal text-fg">Create a DDEV access token. Lifna then shows the command that connects your project.</h3>
                            <form method="POST" action="{{ route('sites.local-access-tokens.store', $site->slug) }}" class="mt-3" data-ddev-token>
                                @csrf
                                <div class="space-y-4">
                                    <input type="hidden" name="environment_id" value="{{ $selectedEnvironment?->id }}">
                                    <p class="text-fg-muted">The token works with <strong class="font-medium text-fg">{{ $environmentName }}</strong> only.
                                    </p>
                                    <div class="sm:max-w-sm">
                                        <div>
                                            <x-lifna::label for="token_name">Token name</x-lifna::label>
                                            <x-lifna::input id="token_name" name="name" type="text" value="{{ old('name', 'DDEV local') }}"
                                                maxlength="120" :error="$errors->get('name')" />
                                        </div>
                                    </div>
                                    <fieldset>
                                        <legend class="mb-1 text-sm font-medium text-fg">What it can do</legend>
                                        <x-lifna::checkbox id="ability-pull" name="abilities[]" value="pull" label="Pull" checked
                                            description="Copy the database and public files to your computer." />
                                        <x-lifna::checkbox id="ability-push" name="abilities[]" value="push" label="Push" :description="'Replace the database and public files of ' . $environmentName . ' with yours.'" />
                                        <x-lifna::checkbox id="ability-lifecycle" name="abilities[]" value="lifecycle" label="Start and pause" checked
                                            :description="'Start or pause ' . $environmentName . '.'" />
                                        @error('abilities')
                                            <p class="mt-1 text-sm text-danger-fg" role="alert">{{ $message }}</p>
                                        @enderror
                                    </fieldset>
                                    <input type="hidden" name="expires_in_days" value="90">
                                    <x-lifna::button icon="lucide:key-round">Create token for {{ $environmentName }}</x-lifna::button>
                                </div>
                            </form>
                        </div>
                    </li>
                    <li class="flex gap-3">
                        <span
                            class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border border-line-strong text-2xs font-semibold text-fg-muted"
                            aria-hidden="true">3</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-fg">Copy the database and public files whenever you need them. Code travels through Git, never through DDEV.</p>
                            <x-lifna::code-block language="In your project" class="mt-2">ddev pull lifna</x-lifna::code-block>
                        </div>
                    </li>
                </ol>
            </x-lifna::card>
        </div>

        <aside class="min-w-0 space-y-6" aria-label="About DDEV access">
            @if ($accessTokens->isNotEmpty())
                <x-lifna::card title="Active tokens" :level="2" data-ddev-tokens>
                    <ul class="divide-y divide-line">
                        @foreach ($accessTokens as $token)
                            <li class="flex items-start justify-between gap-3 py-3 first:pt-0 last:pb-0">
                                <div class="min-w-0 text-xs text-fg-muted">
                                    <p class="break-words text-sm font-medium text-fg">{{ $token->name }}</p>
                                    <p>{{ $token->environment ? app(\App\Services\SiteOverview::class)->environmentLabel($token->environment) : 'All environments' }}
                                        · {{ implode(', ', $token->abilities ?? []) }}</p>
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
                                    <x-lifna::button size="sm" variant="ghost" aria-label="Revoke {{ $token->name }}">Revoke</x-lifna::button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::card>
            @endif

            <x-lifna::card title="Personal data" :level="2">
                <p class="text-fg-muted">
                    @if ($liveEnvironment)
                        When you pull Production, Lifna removes personal data before it leaves: email addresses, passwords, sessions, logs and form submissions.
                    @else
                        A pulled database can hold personal data, so look after it.
                    @endif
                </p>
            </x-lifna::card>

            @if ($liveEnvironment)
                @php $uploadsOpen = $liveEnvironment->acceptsDataUploads(); @endphp
                <x-lifna::card title="Uploads to Production" :level="2" data-upload-window>
                    <p class="text-fg-muted">
                        @if ($uploadsOpen)
                            <code class="font-mono text-xs">ddev push lifna</code> can replace the database and public files of Production
                            until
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
                            <x-lifna::button variant="secondary">{{ $uploadsOpen ? 'Turn uploads off' : 'Allow uploads for an hour' }}</x-lifna::button>
                        </form>
                    @else
                        <p class="mt-3 text-xs text-fg-muted">Ask the site’s owner to change this.</p>
                    @endcan
                </x-lifna::card>
            @endif
        </aside>
    </div>
</x-app-layout>
