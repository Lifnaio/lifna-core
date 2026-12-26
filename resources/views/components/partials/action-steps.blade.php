{{-- An action's steps. The poller in app-layout swaps in a fresh copy from actions.json, so the markup lives only here. --}}
@php
    $marks = ['success' => 'done', 'running' => 'current'];
    $steps = $action->steps ?? [];
@endphp
<x-lifna::timeline label="Steps" data-operation-steps data-action-steps="{{ $action->id }}">
    @foreach ($steps as $step)
        <x-lifna::timeline-item :title="$step['label']" :status="$marks[$step['status'] ?? ''] ?? ($step['status'] ?? 'pending')" :last="$loop->last" data-operation-step data-step-key="{{ $step['key'] }}" />
    @endforeach
</x-lifna::timeline>
