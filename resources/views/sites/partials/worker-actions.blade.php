@php
    $what = $worker->isSchedule() ? 'job' : 'worker';
    $pauseForm = 'worker-pause-' . $worker->id;
@endphp
<form method="POST" action="{{ route('environments.workers.update', [$site->slug, $env->slug, $worker->id]) }}" id="{{ $pauseForm }}" class="hidden">
    @csrf
    @method('PUT')
    <input type="hidden" name="name" value="{{ $worker->name }}">
    <input type="hidden" name="type" value="{{ $worker->type }}">
    <input type="hidden" name="queues" value="{{ implode(', ', $worker->queues ?? []) }}">
    <input type="hidden" name="command" value="{{ $worker->command }}">
    <input type="hidden" name="schedule" value="{{ $worker->schedule }}">
    <input type="hidden" name="timezone" value="{{ $worker->scheduleTimezone() }}">
    <input type="hidden" name="time_limit" value="{{ $worker->time_limit }}">
    <input type="hidden" name="sleep" value="{{ $worker->sleep }}">
    <input type="hidden" name="processes" value="{{ $worker->processes }}">
    <input type="hidden" name="enabled" value="{{ $worker->enabled ? 0 : 1 }}">
</form>
@if ($worker->isSchedule() && !($inHeader ?? false))
    <form method="POST" action="{{ route('environments.workers.run', [$site->slug, $env->slug, $worker->id]) }}" id="worker-run-{{ $worker->id }}"
        class="hidden">@csrf</form>
@endif
<x-lifna::dropdown :id="'worker-menu-' . $worker->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $worker->name" align="right" size="sm" variant="ghost">
    @unless ($inHeader ?? false)
        @if ($worker->isSchedule())
            <x-lifna::dropdown-item icon="lucide:play" data-submit-form="worker-run-{{ $worker->id }}">Run now</x-lifna::dropdown-item>
            <x-lifna::dropdown-item :href="route('sites.workers.show', [$site->slug, $worker->id])" icon="lucide:history">Run history and output</x-lifna::dropdown-item>
        @else
            <x-lifna::dropdown-item :href="route('sites.workers.show', [$site->slug, $worker->id])" icon="lucide:scroll-text">Status and logs</x-lifna::dropdown-item>
        @endif
        <x-lifna::dropdown-item :href="route('sites.workers.edit', [$site->slug, $worker->id])" icon="lucide:pencil">Edit</x-lifna::dropdown-item>
    @endunless
    <x-lifna::dropdown-item :icon="$worker->enabled ? 'lucide:pause' : 'lucide:play'" data-submit-form="{{ $pauseForm }}">{{ $worker->enabled ? 'Pause' : 'Resume' }}</x-lifna::dropdown-item>
    <x-lifna::dropdown-separator />
    <x-lifna::dropdown-item icon="lucide:trash-2" :danger="true"
        onclick="openConfirmModal('worker-remove-{{ $worker->id }}')">Remove…</x-lifna::dropdown-item>
</x-lifna::dropdown>
<x-lifna::confirm-modal :id="'worker-remove-' . $worker->id" :title="'Remove ' . $worker->name . '?'" :message="$worker->isSchedule()
    ? 'It stops running on ' . $env->label() . '. You can add it again later.'
    : 'Its processes stop on ' . $env->label() . '. You can add it again later.'" :confirmLabel="'Remove ' . $what" confirmTone="danger" :action="route('environments.workers.destroy', [$site->slug, $env->slug, $worker->id])" method="DELETE" />
