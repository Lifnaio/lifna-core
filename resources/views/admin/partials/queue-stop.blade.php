@php
    $label = \App\Services\QueueBacklog::jobLabel($job['job']);
    $status = $job['state'] === 'taken' ? $stops[$job['uuid']] ?? null : null;
    $clearing = $status === 'unanswered';
    $warning = match (true) {
        $clearing => 'Its worker hasn’t answered, so it was most likely cut off by a restart. This takes the job off the list and marks it as failed.',
        $job['state'] === 'taken'
            => 'It stops at its current step on the Pod and is marked as failed. Stopping a restore, sync or move part-way can leave the site incomplete.',
        default => 'It is taken off the queue and marked as failed. You can start it again from the site.',
    };
@endphp
@if ($job['uuid'] === '' || $job['job'] === 'ProcessDeletionJob')
    <span class="text-fg-muted">–</span>
@elseif ($status === 'stopping')
    <x-badge tone="warning">Stopping</x-badge>
@else
    <form method="POST" action="{{ route('admin.queue.stop', $job['uuid']) }}" data-confirm="{{ $warning }}"
        data-confirm-title="{{ $clearing ? 'Clear' : 'Stop' }} “{{ $label }}”?" data-confirm-label="{{ $clearing ? 'Clear' : 'Stop' }}">
        @csrf
        @method('DELETE')
        <x-button size="sm" variant="secondary" :icon="$clearing ? 'lucide:x' : 'lucide:square'"
            aria-label="{{ $clearing ? 'Clear' : 'Stop' }} {{ $label }} {{ $job['subject'] }}">{{ $clearing ? 'Clear' : 'Stop' }}</x-button>
    </form>
@endif
