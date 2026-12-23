@props(['site', 'task', 'size' => 'sm', 'rerunVariant' => 'primary'])
@can('update', $site)
    @if ($task->canBeRerun() || $task->canBeCancelled())
        <div {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-2']) }} data-pilot-run-actions="{{ $task->id }}">
            @if ($task->canBeRerun())
                <form method="POST" action="{{ route('security-updates.rerun', [$site->slug, $task]) }}">
                    @csrf
                    <x-button :size="$size" :variant="$rerunVariant" icon="lucide:rotate-ccw">Rerun</x-button>
                </form>
            @endif
            @if ($task->canBeCancelled())
                <form method="POST" action="{{ route('security-updates.cancel', [$site->slug, $task]) }}"
                    data-confirm="Its preview stops and the advisories stay open until you rerun it or the next audit starts a new run."
                    data-confirm-title="Cancel security update run #{{ $task->id }}?" data-confirm-label="Cancel run">
                    @csrf
                    <x-button :size="$size" variant="ghost" icon="lucide:circle-x">Cancel run</x-button>
                </form>
            @endif
        </div>
    @endif
@endcan
