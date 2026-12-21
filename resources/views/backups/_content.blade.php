{{-- Inner content shared by /backups page (full) and the env-show modal. --}}
<div class="space-y-4">
    <div class="flex items-start justify-between gap-4 flex-wrap">
        @php
            $backupBlocker = app(\App\Services\PodBackupService::class)->blockerFor($env);
        @endphp
        <div class="text-sm text-fg-muted">
            @if ($backupBlocker)
                <p class="font-medium text-warning-fg inline-flex items-center gap-1.5">
                    <iconify-icon icon="lucide:triangle-alert" class="text-warning-fg"></iconify-icon>
                    Backups are not running for this environment
                </p>
                <p class="text-xs text-fg-muted mt-0.5">{{ $backupBlocker }}</p>
            @elseif ($env->isProduction())
                <p class="font-medium text-fg inline-flex items-center gap-1.5">
                    <iconify-icon icon="lucide:shield-check" class="text-success-fg"></iconify-icon>
                    Daily auto-backups active
                </p>
                <p class="text-xs text-fg-muted mt-0.5">02:00 UTC daily plus manual on demand. Retained per the platform policy.</p>
            @else
                <p class="font-medium text-fg">Manual backups only</p>
                <p class="text-xs text-fg-muted mt-0.5">Production gets daily auto-backups. Lower environments back up on demand.</p>
            @endif
        </div>
        <form method="POST" action="{{ route('backups.store', [$site->slug, $env->slug]) }}">
            @csrf
            <x-button variant="primary" icon="lucide:plus" :disabled="(bool) $backupBlocker">Back up now</x-button>
        </form>
    </div>

    <div class="bg-surface rounded-xl border border-line overflow-hidden shadow-sm">
        <table class="min-w-full divide-y divide-line">
            <thead class="bg-subtle">
                <tr>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Type</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Status</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Recovery</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Size</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Created</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Expires</th>
                    <th scope="col" class="px-4 py-2.5 text-right text-[11px] font-semibold text-fg-muted uppercase tracking-wider">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse($backups as $backup)
                    @php
                        $statusTone = match ($backup->status) {
                            'complete' => 'success',
                            'failed' => 'danger',
                            'running' => 'info',
                            default => 'neutral',
                        };
                        $isAuto = str_contains((string) $backup->type, 'auto');
                    @endphp
                    <tr class="hover:bg-subtle">
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2">
                                <iconify-icon icon="{{ $isAuto ? 'lucide:clock' : 'lucide:user' }}" class="text-fg-subtle text-base"></iconify-icon>
                                <span class="text-sm text-fg-muted">{{ ucfirst(str_replace('_', ' ', $backup->type)) }}</span>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <x-badge :tone="$statusTone" :pulse="$backup->status === 'running'">{{ ucfirst($backup->status) }}</x-badge>
                            @if ($backup->status === 'failed')
                                <p class="mt-1 max-w-xs break-words text-xs text-danger-fg" data-backup-failure>
                                    {{ $backup->failure_reason ?: 'No reason was recorded for this backup. Try again, and contact support if it keeps failing.' }}
                                </p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs text-fg-muted">{{ ucfirst($backup->retention_tier ?? 'daily') }} ·
                            {{ $backup->verified_at ? 'verified' : 'pending' }} · {{ $backup->offsite_status ?? 'local' }}</td>
                        <td class="px-4 py-3 text-sm text-fg-muted tabular-nums">{{ $backup->size_formatted }}</td>
                        <td class="px-4 py-3 text-sm text-fg-muted" title="{{ $backup->created_at->toDayDateTimeString() }}">
                            {{ $backup->created_at->diffForHumans() }}</td>
                        <td class="px-4 py-3 text-sm text-fg-muted">{{ $backup->expires_at?->format('d M Y') ?? '—' }}</td>
                        <td class="px-4 py-3">
                            @if ($backup->status === 'complete')
                                <div class="flex items-center justify-end gap-2 flex-wrap">
                                    <a href="{{ route('backups.download', [$site->slug, $backup->id, 'db']) }}"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-accent-fg hover:text-accent-fg px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-accent/30">
                                        <iconify-icon icon="lucide:database" class="text-xs"></iconify-icon> DB
                                    </a>
                                    <a href="{{ route('backups.download', [$site->slug, $backup->id, 'files']) }}"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-accent-fg hover:text-accent-fg px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-accent/30">
                                        <iconify-icon icon="lucide:files" class="text-xs"></iconify-icon> Files
                                    </a>
                                    <button type="button" onclick="openConfirmModal('confirm-restore-{{ $backup->id }}')"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-warning-fg hover:text-warning-fg border border-warning-line hover:border-warning-line px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-warning/30">
                                        <iconify-icon icon="lucide:rotate-ccw" class="text-xs"></iconify-icon> Restore
                                    </button>
                                </div>
                                <x-confirm-modal id="confirm-restore-{{ $backup->id }}" title="Restore this backup?"
                                    message="The target environment will be overwritten." confirmLabel="Yes, restore" confirmTone="warning" :action="route('backups.restore', [$site->slug, $backup->id])">
                                    <x-slot:form>
                                        <input type="hidden" name="target_environment_id" value="{{ $backup->environment_id }}">
                                        <input type="hidden" name="confirmed" value="1">
                                    </x-slot:form>
                                    <x-slot:extra>
                                        <div class="rounded-lg bg-warning-soft border border-warning-line p-3 text-xs text-warning-fg">
                                            <p class="flex items-start gap-1.5">
                                                <iconify-icon icon="lucide:info" class="text-warning-fg mt-0.5"></iconify-icon>
                                                <span>Recommended: restore to a test environment first to verify the snapshot before touching production.</span>
                                            </p>
                                        </div>
                                        <dl class="text-xs text-fg-muted mt-3 space-y-1">
                                            <div class="flex justify-between">
                                                <dt>Backup</dt>
                                                <dd class="font-mono text-fg">#{{ $backup->id }} ({{ $backup->size_formatted }})</dd>
                                            </div>
                                            <div class="flex justify-between">
                                                <dt>Created</dt>
                                                <dd>{{ $backup->created_at->diffForHumans() }}</dd>
                                            </div>
                                        </dl>
                                    </x-slot:extra>
                                </x-confirm-modal>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-6 py-8">
                            <x-empty-state icon="lucide:archive" title="No backups yet" description="Create a manual backup before risky operations." />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $backups->links() }}
</div>
