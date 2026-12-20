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
<x-usage-meter label="Database and files" unit="GB" :used="$storage['used_mb'] / 1024" :quota="$storage['quota_mb'] / 1024" :segments="[
    ['label' => 'Database', 'value' => $storage['db_mb'] / 1024, 'tone' => 'primary'],
    ['label' => 'Files', 'value' => $storage['files_mb'] / 1024, 'tone' => 'secondary'],
]" />
@if ($storage['hard_block'])
    <p class="text-xs text-danger-fg mt-2">Over quota — deploys are blocked. Buy more storage to continue.</p>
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

@if ($storage['recorded_at'])
    <p class="text-xs text-fg-subtle mt-2">Measured {{ $storage['recorded_at']->diffForHumans() }}.</p>
@endif
