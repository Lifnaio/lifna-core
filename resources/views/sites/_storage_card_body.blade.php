{{--
    Inner content of the storage card. Rendered both inline by sites/show.blade.php
    and as a JSON-payload html field by StorageController::refresh — so AJAX-driven
    auto-refresh on page load can swap the whole body with fresh values without a
    page reload.
--}}
@php
    $quotaGb = $storage['quota_mb'] / 1024;
    $includedGb = ($storage['included_mb'] ?? config('lifna.storage.included_mb')) / 1024;
    $addonGb = ($storage['addon_mb'] ?? 0) / 1024;
@endphp
<div class="mb-3 grid grid-cols-2 gap-2 text-xs">
    <div class="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2">
        <p class="text-slate-500">Total allowance</p>
        <p class="mt-0.5 font-semibold text-slate-900">{{ number_format($quotaGb, 1) }} GB</p>
    </div>
    <div class="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2">
        <p class="text-slate-500">Add-ons</p>
        <p class="mt-0.5 font-semibold text-slate-900">{{ $storage['addon_blocks'] ?? $site->storage_addon_blocks }} × 10 GB</p>
    </div>
</div>
<x-usage-meter label="Used" unit="MB" :used="$storage['used_mb']" :quota="$storage['quota_mb']" :segments="[
    ['label' => 'Database', 'value' => $storage['db_mb'], 'tone' => 'primary'],
    ['label' => 'Files', 'value' => $storage['files_mb'], 'tone' => 'secondary'],
]" />
@if ($storage['hard_block'])
    <p class="text-xs text-red-600 mt-2">Over quota — deploys are blocked. Buy more storage to continue.</p>
@elseif($storage['soft_warn'])
    <p class="text-xs text-amber-700 mt-2">Approaching the storage limit.</p>
@endif
@if ($site->storage_addon_blocks > 0)
    <p class="text-xs text-slate-500 mt-2">{{ number_format($includedGb, 1) }} GB included + {{ number_format($addonGb, 1) }} GB add-ons
        ({{ '£' . number_format(($site->storage_addon_blocks * config('lifna.storage.block_price_pence')) / 100, 2) }}/mo).</p>
@else
    <p class="text-xs text-slate-500 mt-2">{{ number_format($includedGb, 1) }} GB included. Add 10 GB blocks when this site grows.</p>
@endif

{{-- Solr index — shown for visibility but NOT counted toward quota; the
     £8/mo Solr addon fee covers the index disk separately. --}}
@if ($site->solr_enabled && $site->solr_addon_active)
    <div class="mt-3 pt-3 border-t border-slate-100 flex items-center justify-between text-xs">
        <span class="inline-flex items-center gap-1.5 text-slate-600">
            <iconify-icon icon="lucide:search" class="text-sm text-slate-400"></iconify-icon>
            Solr index
            <span class="text-slate-400 font-normal">(addon, not in quota)</span>
        </span>
        <span class="font-medium text-slate-700 tabular-nums">{{ number_format($storage['solr_mb'] ?? 0, 1) }} MB</span>
    </div>
@endif

@if ($storage['recorded_at'])
    <p class="text-xs text-slate-400 mt-2">Measured {{ $storage['recorded_at']->diffForHumans() }}.</p>
@endif
