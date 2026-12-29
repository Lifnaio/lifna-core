{{-- One-off archives, for people who don't use DDEV. A project that keeps pulling belongs on the DDEV tab. --}}
@php
    $exportable = $selectedEnvironment?->status === 'active';
    $supportsLocalDevKit = $site->usesMariadb();
    $expiryHours = (int) config('lifna.export_expiry_hours', 168);
    $expiryLabel = $expiryHours % 24 === 0 ? trans_choice(':count day|:count days', $expiryHours / 24) : trans_choice(':count hour|:count hours', $expiryHours);
    $asked = request('type');
    $defaultType = $codeExportsUnavailable ? 'site_db' : 'full_site';
    $selectedType = old('type', in_array($asked, ['full_site', 'site_db', 'site_files', 'site_code', 'local_dev_kit'], true) ? $asked : $defaultType);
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
    // The three most people want come first. The rest are a click away, and open when one of them is chosen.
    $moreTypes = ['local_dev_kit', 'site_code'];
    $showMore = in_array($selectedType, $moreTypes, true);
@endphp
<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]" data-data-panel="export">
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
                            @foreach (array_diff_key($exportTypes, array_flip($moreTypes)) as $value => $type)
                                @include('sites.data.export-type')
                            @endforeach
                            <details class="group/more" data-export-more @if ($showMore) open @endif>
                                <summary
                                    class="flex cursor-pointer list-none items-center gap-2 bg-surface px-3 py-2.5 text-sm text-fg-muted hover:bg-subtle hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent [&::-webkit-details-marker]:hidden">
                                    <iconify-icon icon="lucide:chevron-right" class="text-base transition-transform group-open/more:rotate-90"
                                        aria-hidden="true"></iconify-icon>
                                    More choices: local dev kit, code only
                                </summary>
                                <div class="divide-y divide-line border-t border-line">
                                    @foreach (array_intersect_key($exportTypes, array_flip($moreTypes)) as $value => $type)
                                        @include('sites.data.export-type')
                                    @endforeach
                                </div>
                            </details>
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

                    <x-lifna::button icon="lucide:download" class="w-full sm:w-auto max-sm:h-auto max-sm:min-h-8 max-sm:whitespace-normal max-sm:py-1.5"
                        :disabled="!$exportable">Prepare export of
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
                                        @elseif ($expired || $export->status === 'failed')
                                            @if ($export->environment)
                                                <x-lifna::button size="sm" variant="secondary" data-export-again :href="route('exports.create', [
                                                    $site->slug,
                                                    'tab' => 'export',
                                                    'type' => $export->type,
                                                    'env' => $export->environment->slug,
                                                ])"
                                                    :aria-label="($expired ? 'Export ' : 'Try ') . $export->typeLabel() . ' again'">{{ $expired ? 'Export again' : 'Try again' }}</x-lifna::button>
                                            @endif
                                        @else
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
            <p class="text-fg-muted">An export is a one-off copy of the environment as it is now. For fresh data more than once, <x-lifna::link
                    :href="$tabLink('ddev')">connect DDEV</x-lifna::link> instead.</p>
            <p class="mt-2 text-fg-muted">Lifna emails you when an export is ready. It is stored encrypted and deleted after {{ $expiryLabel }}.</p>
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
