@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $summary =
        $blocks > 0
            ? 'Add-ons: ' . $blocks . ' × ' . $unit . ' · ' . $money($blocks * $pricePence) . '/mo'
            : 'Need more? Add ' . $unit . ' for ' . $money($pricePence) . '/mo.';
    $addLabel = 'Add ' . $unit . ' (' . $money($pricePence) . '/mo)';
    $removeLabel = 'Remove ' . $unit;
    $confirmText = 'Remove ' . $unit . '? You get credit for the rest of this month.';
    $removeDisabled = $blocks === 0 || $blockedReason !== null;
@endphp
<div class="mt-2 rounded-lg bg-subtle px-3 py-2 text-xs" data-addon-stepper="{{ $addon }}">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <span class="text-fg-muted">{{ $summary }}</span>
        @if ($canManage)
            <div class="flex items-center gap-2">
                @if ($blocks > 0)
                    <form method="POST" action="{{ route('sites.addon-blocks.remove', [$site->slug, $addon]) }}"
                        onsubmit="return confirm(@js($confirmText))">
                        @csrf
                        <button type="submit" @disabled($removeDisabled) title="{{ $blockedReason ?? $removeLabel }}"
                            class="inline-flex items-center gap-1 rounded-md border border-line-control bg-surface px-2 py-1 font-semibold text-fg-muted hover:bg-subtle disabled:cursor-not-allowed disabled:opacity-50">
                            <iconify-icon icon="lucide:minus"></iconify-icon>
                            <span>{{ $removeLabel }}</span>
                        </button>
                    </form>
                @endif
                <form method="POST" action="{{ route('sites.addon-blocks.add', [$site->slug, $addon]) }}">
                    @csrf
                    <button type="submit"
                        class="inline-flex items-center gap-1 rounded-md bg-accent-solid px-2 py-1 font-semibold text-accent-on hover:bg-accent-solid-hover">
                        <iconify-icon icon="lucide:plus"></iconify-icon>
                        <span>{{ $addLabel }}</span>
                    </button>
                </form>
            </div>
        @endif
    </div>
    @if ($canManage && $blocks > 0 && $blockedReason !== null)
        <p class="mt-1.5 text-fg-muted" data-addon-remove-blocked>{{ $blockedReason }}</p>
    @endif
</div>
