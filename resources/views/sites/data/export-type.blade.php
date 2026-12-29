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
    <input type="radio" name="type" value="{{ $value }}" required @checked($selectedType === $value && $unavailable === null) @disabled($unavailable !== null)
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
