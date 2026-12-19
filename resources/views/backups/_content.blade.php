{{-- Inner content shared by /backups page (full) and the env-show modal. --}}
<div class="space-y-4">
    <div class="flex items-start justify-between gap-4 flex-wrap">
        @php
            $backupBlocker = app(\App\Services\PodBackupService::class)->blockerFor($env);
        @endphp
        <div class="text-sm text-slate-600">
            @if ($backupBlocker)
                <p class="font-medium text-amber-800 inline-flex items-center gap-1.5">
                    <iconify-icon icon="lucide:triangle-alert" class="text-amber-600"></iconify-icon>
                    Backups are not running for this environment
                </p>
                <p class="text-xs text-slate-500 mt-0.5">{{ $backupBlocker }}</p>
            @elseif ($env->isProduction())
                <p class="font-medium text-slate-900 inline-flex items-center gap-1.5">
                    <iconify-icon icon="lucide:shield-check" class="text-emerald-600"></iconify-icon>
                    Daily auto-backups active
                </p>
                <p class="text-xs text-slate-500 mt-0.5">02:00 UTC daily plus manual on demand. Retained per the platform policy.</p>
            @else
                <p class="font-medium text-slate-900">Manual backups only</p>
                <p class="text-xs text-slate-500 mt-0.5">Production gets daily auto-backups. Lower environments back up on demand.</p>
            @endif
        </div>
        <form method="POST" action="{{ route('backups.store', [$site->slug, $env->slug]) }}">
            @csrf
            <x-button variant="primary" icon="lucide:plus" :disabled="(bool) $backupBlocker">Back up now</x-button>
        </form>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden shadow-sm">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Type</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Recovery</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Size</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Created</th>
                    <th scope="col" class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Expires</th>
                    <th scope="col" class="px-4 py-2.5 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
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
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2">
                                <iconify-icon icon="{{ $isAuto ? 'lucide:clock' : 'lucide:user' }}" class="text-slate-400 text-base"></iconify-icon>
                                <span class="text-sm text-slate-700">{{ ucfirst(str_replace('_', ' ', $backup->type)) }}</span>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <x-badge :tone="$statusTone" :pulse="$backup->status === 'running'">{{ ucfirst($backup->status) }}</x-badge>
                            @if ($backup->status === 'failed')
                                <p class="mt-1 max-w-xs break-words text-xs text-red-700" data-backup-failure>
                                    {{ $backup->failure_reason ?: 'No reason was recorded for this backup. Try again, and contact support if it keeps failing.' }}
                                </p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs text-slate-600">{{ ucfirst($backup->retention_tier ?? 'daily') }} ·
                            {{ $backup->verified_at ? 'verified' : 'pending' }} · {{ $backup->offsite_status ?? 'local' }}</td>
                        <td class="px-4 py-3 text-sm text-slate-600 tabular-nums">{{ $backup->size_formatted }}</td>
                        <td class="px-4 py-3 text-sm text-slate-600" title="{{ $backup->created_at->toDayDateTimeString() }}">
                            {{ $backup->created_at->diffForHumans() }}</td>
                        <td class="px-4 py-3 text-sm text-slate-500">{{ $backup->expires_at?->format('d M Y') ?? '—' }}</td>
                        <td class="px-4 py-3">
                            @if ($backup->status === 'complete')
                                <div class="flex items-center justify-end gap-2 flex-wrap">
                                    <a href="{{ route('backups.download', [$site->slug, $backup->id, 'db']) }}"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-900 px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                        <iconify-icon icon="lucide:database" class="text-xs"></iconify-icon> DB
                                    </a>
                                    <a href="{{ route('backups.download', [$site->slug, $backup->id, 'files']) }}"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-900 px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                        <iconify-icon icon="lucide:files" class="text-xs"></iconify-icon> Files
                                    </a>
                                    <button type="button" onclick="openConfirmModal('confirm-restore-{{ $backup->id }}')"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-amber-700 hover:text-amber-900 border border-amber-200 hover:border-amber-300 px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-amber-500/30">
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
                                        <div class="rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-900">
                                            <p class="flex items-start gap-1.5">
                                                <iconify-icon icon="lucide:info" class="text-amber-700 mt-0.5"></iconify-icon>
                                                <span>Recommended: restore to a test environment first to verify the snapshot before touching production.</span>
                                            </p>
                                        </div>
                                        <dl class="text-xs text-slate-600 mt-3 space-y-1">
                                            <div class="flex justify-between">
                                                <dt>Backup</dt>
                                                <dd class="font-mono text-slate-900">#{{ $backup->id }} ({{ $backup->size_formatted }})</dd>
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
