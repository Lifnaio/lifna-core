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
    <input type="hidden" name="time_limit" value="{{ $worker->time_limit }}">
    <input type="hidden" name="sleep" value="{{ $worker->sleep }}">
    <input type="hidden" name="processes" value="{{ $worker->processes }}">
    <input type="hidden" name="enabled" value="{{ $worker->enabled ? 0 : 1 }}">
</form>
<x-lifna::dropdown :id="'worker-menu-' . $worker->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $worker->name" align="right" size="sm" variant="ghost">
    @if ($worker->isSchedule() && $worker->last_run_output)
        <x-lifna::dropdown-item icon="lucide:scroll-text" onclick="document.getElementById('worker-output-{{ $worker->id }}').showModal()">Last
            output</x-lifna::dropdown-item>
    @endif
    <x-lifna::dropdown-item :href="route('sites.workers.edit', [$site->slug, $worker->id])" icon="lucide:pencil">Edit</x-lifna::dropdown-item>
    <x-lifna::dropdown-item :icon="$worker->enabled ? 'lucide:pause' : 'lucide:play'" data-submit-form="{{ $pauseForm }}">{{ $worker->enabled ? 'Pause' : 'Resume' }}</x-lifna::dropdown-item>
    <x-lifna::dropdown-separator />
    <x-lifna::dropdown-item icon="lucide:trash-2" :danger="true"
        onclick="openConfirmModal('worker-remove-{{ $worker->id }}')">Remove…</x-lifna::dropdown-item>
</x-lifna::dropdown>
<x-lifna::confirm-modal :id="'worker-remove-' . $worker->id" :title="'Remove ' . $worker->name . '?'" :message="$worker->isSchedule()
    ? 'It stops running on ' . $env->label() . '. You can add it again later.'
    : 'Its processes stop on ' . $env->label() . '. You can add it again later.'" :confirmLabel="'Remove ' . $what" confirmTone="danger" :action="route('environments.workers.destroy', [$site->slug, $env->slug, $worker->id])" method="DELETE" />
@if ($worker->isSchedule() && $worker->last_run_output)
    <x-lifna::dialog size="lg" :id="'worker-output-' . $worker->id" :title="'Last output of ' . $worker->name">
        <x-lifna::code-block language="text">{{ $worker->last_run_output }}</x-lifna::code-block>
    </x-lifna::dialog>
@endif
