{{-- $rows: label, detail, amount and an optional note under the amount. --}}
<dl class="divide-y divide-line text-sm">
    @foreach ($rows as [$label, $detail, $amount, $note])
        <div class="flex items-start justify-between gap-4 px-4 py-3 sm:px-5">
            <dt class="min-w-0">
                <span class="font-medium text-fg">{{ $label }}</span>
                @if ($detail)
                    <span class="block text-fg-muted">{{ $detail }}</span>
                @endif
            </dt>
            <dd class="flex-shrink-0 text-right font-mono tabular-nums text-fg">{{ $amount }}
                @if ($note)
                    <span class="block font-sans text-xs text-fg-muted">{{ $note }}</span>
                @endif
            </dd>
        </div>
    @endforeach
</dl>
