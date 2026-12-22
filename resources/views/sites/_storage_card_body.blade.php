{{--
    Inner content of the storage card. Rendered both inline by sites/show.blade.php
    and as a JSON-payload html field by StorageController::refresh — so AJAX-driven
    auto-refresh on page load can swap the whole body with fresh values without a
    page reload.
--}}
@php
    $quotaGb = $storage['quota_mb'] / 1024;
    $includedGb = ($storage['included_mb'] ?? config('lifna.storage.included_mb')) / 1024;
@endphp
@if (!$storage['recorded_at'])
    <p class="text-sm text-fg-muted" data-storage-unmeasured>Not measured yet. The first measurement arrives within a day of the site being live.</p>
@endif
@if ($storage['recorded_at'] && ($site->isDedicated() || $site->runsOnOwnServer()))
    @php
        $gb = fn(float $mb): string => $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, 0) . ' MB';
    @endphp
    <dl class="grid grid-cols-3 gap-3 text-sm" data-storage-own-server>
        <div>
            <dt class="text-xs text-fg-muted">Database</dt>
            <dd class="font-mono text-fg">{{ $gb($storage['db_mb']) }}</dd>
        </div>
        <div>
            <dt class="text-xs text-fg-muted">Files</dt>
            <dd class="font-mono text-fg">{{ $gb($storage['files_mb']) }}</dd>
        </div>
        <div>
            <dt class="text-xs text-fg-muted">Total</dt>
            <dd class="font-mono text-fg">{{ $gb($storage['used_mb']) }}</dd>
        </div>
    </dl>
    <p class="text-xs text-fg-muted mt-2">Stored on {{ $site->ownServer()?->name ?? 'your server' }}. Its disk is the limit, shown under Hosting.</p>
@elseif (!$site->isDedicated() && !$site->runsOnOwnServer())
    @if ($storage['recorded_at'])
        <x-usage-meter label="Database and files" unit="GB" :used="$storage['used_mb'] / 1024" :quota="$storage['quota_mb'] / 1024" :segments="[
            ['label' => 'Database', 'value' => $storage['db_mb'] / 1024, 'tone' => 'primary'],
            ['label' => 'Files', 'value' => $storage['files_mb'] / 1024, 'tone' => 'secondary'],
        ]" />
    @endif
    @if ($storage['hard_block'])
        <p class="text-xs text-danger-fg mt-2">Over the storage allowance, so deploys are paused. Free up space, or contact support.</p>
    @elseif($storage['soft_warn'])
        <p class="text-xs text-warning-fg mt-2">Approaching the storage limit.</p>
    @endif
    @if ($site->storage_addon_blocks > 0)
        <p class="text-xs text-fg-muted mt-2">Total allowance {{ number_format($quotaGb, 1) }} GB: {{ number_format($includedGb, 1) }} GB included +
            {{ $storage['addon_blocks'] ?? $site->storage_addon_blocks }} × 10 GB add-ons
            ({{ '£' . number_format(($site->storage_addon_blocks * config('lifna.storage.block_price_pence')) / 100, 2) }}/mo).</p>
    @else
        <p class="text-xs text-fg-muted mt-2">{{ number_format($includedGb, 1) }} GB included for database and files combined.</p>
    @endif

@endif

@if ($storage['recorded_at'])
    <p class="text-xs text-fg-subtle mt-2">Measured {{ $storage['recorded_at']->diffForHumans() }}.</p>
@endif
