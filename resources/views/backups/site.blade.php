@php
    $overview = app(\App\Services\SiteOverview::class);
    $blocker = $env ? app(\App\Services\PodBackupService::class)->blockerFor($env) : null;
    $testEnv = $env?->isProduction() ? $environments->firstWhere('type', 'development') : null;
    $retention = (array) ($summary['retention'] ?? []);
    $why = fn($backup) => match ($backup->type) {
        'automated' => 'Nightly',
        'pre_deploy' => 'Before a deploy',
        'pre_sync' => 'Before copying data in',
        'export' => 'For a site export',
        'manual' => 'Manual' . ($backup->createdBy ? ', by ' . $backup->createdBy->name : ''),
        default => ucfirst(str_replace('_', ' ', (string) $backup->type)),
    };
    $when = fn($date) => $date->isToday()
        ? 'Today, ' . $date->format('H:i')
        : ($date->isYesterday()
            ? 'Yesterday, ' . $date->format('H:i')
            : $date->format('j F, H:i'));
@endphp
<x-app-layout title="Backups" :currentSite="$site">
    <x-page-header title="Backups" subtitle="Copies of the database and files you can restore from." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Backups'],
    ]">
        @if ($env && Gate::allows('deploy', $site))
            <x-slot:actions>
                <form method="POST" action="{{ route('backups.store', [$site->slug, $env->slug]) }}">
                    @csrf
                    <x-lifna::button type="submit" icon="lucide:archive" :disabled="(bool) $blocker">Back up now</x-lifna::button>
                </form>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if (!$env)
        <div class="rounded-card border border-line bg-surface">
            <x-empty-state icon="lucide:archive" title="No environments yet" :level="2"
                description="Backups appear here once the site has an environment to back up." />
        </div>
    @else
        @include('components.partials.environment-picker', ['environments' => $environments, 'env' => $env])

        @if ($blocker)
            <x-lifna::alert tone="warning" title="Backups are not running for this environment" class="mb-6">{{ $blocker }}</x-lifna::alert>
        @endif

        @php
            $latestFailed = ($summary['latest'] ?? null)?->status === 'failed';
            $backupStats = [
                [
                    'label' => 'Last successful backup',
                    'value' => $summary['last'] ? $when($summary['last']->created_at) : 'None yet',
                    'hint' => $summary['last']
                        ? trim($summary['last']->size_formatted . ($summary['last']->verified_at ? ' · checksum verified' : ' · not checked yet'))
                        : null,
                ],
                [
                    'label' => 'Next scheduled backup',
                    'value' => $summary['next']
                        ? ($summary['next']->isToday() ? 'Tonight, ' : 'Tomorrow, ') . $summary['next']->format('H:i') . ' ' . $summary['timezone']
                        : ($blocker && $env->isProduction()
                            ? 'Paused'
                            : 'On demand'),
                    'hint' => $summary['next']
                        ? 'and before every deploy'
                        : ($blocker && $env->isProduction()
                            ? 'see the note above'
                            : 'only Production is backed up every night'),
                ],
                [
                    'label' => 'Restore points',
                    'value' => (string) $summary['count'],
                    'hint' => $summary['oldest'] ? 'oldest ' . $summary['oldest']->created_at->format('j F') : null,
                ],
                [
                    'label' => 'Stored off the server',
                    'value' => $summary['last'] && $summary['last']->offsite_status === 'complete' ? 'Yes' : ($summary['last'] ? 'Not yet' : '–'),
                    'hint' => $summary['last'] && $summary['last']->offsite_status === 'complete' ? 'copy in object storage' : null,
                ],
            ];
        @endphp
        @if ($latestFailed)
            <x-lifna::alert tone="danger" title="The last backup failed" class="mb-6" data-backup-latest-failed>
                {{ $why($summary['latest']) }} backup, {{ $when($summary['latest']->created_at) }}.
                {{ $summary['last'] ? 'The newest restore point is from ' . $when($summary['last']->created_at) . '.' : 'There is no restore point yet.' }}
            </x-lifna::alert>
        @endif
        <x-lifna::stats class="{{ $summary['storage'] ?? null ? 'mb-2' : 'mb-6' }}" data-backup-summary :items="$backupStats" />
        @if ($summary['storage'] ?? null)
            <p class="mb-6 flex items-center gap-1.5 text-xs text-fg-muted" data-backup-storage="{{ $summary['storage']['brand'] }}">
                Off-server copies are kept in
                <x-lifna::brand-logo :brand="$summary['storage']['brand']" size="xs" />{{ $summary['storage']['label'] }}.
            </p>
        @endif

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0">
                @if ($backups->isEmpty())
                    <div class="rounded-card border border-line bg-surface">
                        <x-empty-state icon="lucide:archive" title="No backups yet" :level="2" :description="$env->isProduction()
                            ? 'The first backup is taken tonight at 02:00, or straight away if you choose Back up now.'
                            : 'Test and preview environments back up when you choose Back up now.'" />
                    </div>
                @else
                    <x-lifna::table :caption="'Restore points for ' . $overview->environmentLabel($env)" data-backup-table>
                        <thead class="border-b border-line text-left text-xs text-fg-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2.5 font-medium">Taken ({{ $summary['timezone'] ?? 'UTC' }})</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Kept as</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Size</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Check</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Kept until</th>
                                <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($backups as $backup)
                                @php
                                    [$checkTone, $check] = match (true) {
                                        $backup->status === 'failed' => ['danger', 'Failed'],
                                        $backup->status === 'running' => ['running', 'Running'],
                                        $backup->verified_at !== null => ['success', 'Checksum verified'],
                                        default => ['neutral', 'Not checked yet'],
                                    };
                                    $taken = $when($backup->created_at);
                                @endphp
                                <tr class="max-sm:relative" data-backup-row="{{ $backup->id }}">
                                    <td data-primary class="px-4 py-3 max-sm:!pr-10">
                                        <span class="font-medium text-fg">{{ $taken }}</span>
                                        <span class="mt-0.5 block text-xs text-fg-muted">{{ $why($backup) }}</span>
                                        @if ($backup->status === 'failed')
                                            <span class="mt-1 block text-xs text-danger-fg"
                                                data-backup-failure>{{ $backup->failure_reason ?: 'No reason was recorded for this backup. Try again, and contact support if it keeps failing.' }}</span>
                                        @endif
                                    </td>
                                    <td data-label="Kept as" class="px-4 py-3">
                                        <x-lifna::badge>{{ ucfirst($backup->retention_tier ?? 'daily') }}</x-lifna::badge>
                                    </td>
                                    <td data-label="Size" class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ $backup->size_formatted }}</td>
                                    <td data-label="Check" class="px-4 py-3"><span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot
                                                :tone="$checkTone" :label="$check" />{{ $check }}</span></td>
                                    <td data-label="Kept until" class="whitespace-nowrap px-4 py-3 text-fg-muted">
                                        {{ $backup->expires_at?->format('j F Y') ?? 'Until deleted' }}</td>
                                    <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                                        @if ($backup->status === 'complete' && Gate::allows('deploy', $site))
                                            <x-lifna::dropdown id="backup-{{ $backup->id }}" icon="lucide:ellipsis"
                                                ariaLabel="Actions for the backup taken {{ $taken }}" align="right" size="sm" variant="ghost">
                                                @if ($testEnv)
                                                    <x-lifna::dropdown-item icon="lucide:flask-conical"
                                                        onclick="openConfirmModal('confirm-restore-test-{{ $backup->id }}')">Restore to
                                                        Test…</x-lifna::dropdown-item>
                                                @endif
                                                <x-lifna::dropdown-item :href="route('backups.download', [$site->slug, $backup->id, 'db'])" icon="lucide:database">Download database</x-lifna::dropdown-item>
                                                <x-lifna::dropdown-item :href="route('backups.download', [$site->slug, $backup->id, 'files'])" icon="lucide:files">Download files</x-lifna::dropdown-item>
                                                <x-lifna::dropdown-separator />
                                                <x-lifna::dropdown-item icon="lucide:rotate-ccw"
                                                    onclick="openConfirmModal('confirm-restore-{{ $backup->id }}')">Restore to
                                                    {{ $overview->environmentLabel($env) }}…</x-lifna::dropdown-item>
                                            </x-lifna::dropdown>
                                            @foreach (array_filter([$env, $testEnv]) as $target)
                                                <x-confirm-modal :id="($target->id === $env->id ? 'confirm-restore-' : 'confirm-restore-test-') . $backup->id" :title="'Restore ' . $overview->environmentLabel($target) . ' from this backup?'" :message="$overview->environmentLabel($target) .
                                                    '\'s database and files are replaced with the copy taken ' .
                                                    $taken .
                                                    '. Anything added or changed there since then is lost.'" confirmLabel="Restore"
                                                    :confirmTone="$target->isProduction() ? 'danger' : 'warning'" :action="route('backups.restore', [$site->slug, $backup->id])">
                                                    <x-slot:form>
                                                        <input type="hidden" name="target_environment_id" value="{{ $target->id }}">
                                                        <input type="hidden" name="confirmed" value="1">
                                                    </x-slot:form>
                                                    @if ($target->isProduction())
                                                        <x-slot:extra>
                                                            <p class="text-sm text-fg-muted">Visitors see the restored site straight away. Restoring to Test
                                                                first is the safer way to look inside a backup.</p>
                                                        </x-slot:extra>
                                                    @endif
                                                </x-confirm-modal>
                                            @endforeach
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                    <div class="mt-4">{{ $backups->links() }}</div>
                @endif
            </div>

            <div class="min-w-0 space-y-6">
                <x-lifna::card title="Retention policy" :level="2" data-retention-policy>
                    {{-- Read from the configured policy, never fixed text. --}}
                    <dl class="divide-y divide-line">
                        @foreach (['daily' => ['day', 'Daily'], 'weekly' => ['week', 'Weekly'], 'monthly' => ['month', 'Monthly']] as $tier => [$unit, $label])
                            @if (!empty($retention[$tier]))
                                <div class="flex items-baseline justify-between gap-4 py-2">
                                    <dt class="font-medium text-fg">{{ $label }}</dt>
                                    <dd class="text-fg-muted">kept for {{ $retention[$tier] }} {{ str($unit)->plural($retention[$tier]) }}</dd>
                                </div>
                            @endif
                        @endforeach
                    </dl>
                </x-lifna::card>
                <x-lifna::card title="Verification" :level="2">
                    <p class="text-fg-muted">Each backup is checked against its checksum as soon as it is taken, so a damaged or incomplete copy is marked here.
                    </p>
                    <p class="mt-2 text-fg-muted" data-backup-not-restored>Lifna does not restore it to try it out. To be sure the site works from a backup,
                        restore it to
                        {{ $testEnv ? 'Test' : 'a test environment' }}.</p>
                </x-lifna::card>
                @if ($env->isProduction())
                    <x-lifna::card title="Restoring Production" :level="2">
                        <p class="text-fg-muted">Restoring replaces the live site's database and files. Restore to Test first to look inside a backup.</p>
                    </x-lifna::card>
                @endif
            </div>
        </div>
    @endif
</x-app-layout>
