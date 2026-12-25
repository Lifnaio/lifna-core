@php
    $head = 'px-4 py-2.5 font-medium';
    $now = now()->getTimestamp();
@endphp
<x-app-layout title="Queue">
    <x-page-header title="Queue" subtitle="Background work that is running or waiting.">
        <x-slot:actions>
            <x-button :href="route('admin.queue')" variant="secondary" icon="lucide:refresh-cw">Refresh</x-button>
        </x-slot:actions>
    </x-page-header>

    @if (!$readable)
        <x-card>
            <x-empty-state icon="lucide:unplug" title="The queue can’t be read"
                description="Redis may be unreachable, or this queue connection can’t be listed." />
        </x-card>
    @else
        <h2 class="mb-1 text-lg font-semibold text-fg">Taken by a worker</h2>
        <p class="mb-3 text-sm text-fg-muted">A job taken before the last Lifna deploy was cut off. It stays here for about half an hour but holds up no worker.
            Stop it to clear it sooner.</p>
        @if ($taken === [])
            <x-card>
                <p class="text-sm text-fg-muted">No jobs are running.</p>
            </x-card>
        @else
            <x-lifna::table caption="Jobs taken by a worker">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="{{ $head }}">Job</th>
                        <th scope="col" class="{{ $head }}">Site or environment</th>
                        <th scope="col" class="{{ $head }}">Queue</th>
                        <th scope="col" class="{{ $head }}">Attempts</th>
                        <th scope="col" class="{{ $head }}">Taken</th>
                        <th scope="col" class="{{ $head }}"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($taken as $job)
                        <tr>
                            <td data-primary class="px-4 py-3 font-medium text-fg">{{ \App\Services\QueueBacklog::jobLabel($job['job']) }}</td>
                            <td data-label="Site or environment" class="px-4 py-3">{{ $job['subject'] ?: '–' }}</td>
                            <td data-label="Queue" class="px-4 py-3 text-fg-muted">{{ $job['queue'] }}</td>
                            <td data-label="Attempts" class="px-4 py-3 tabular-nums text-fg-muted">{{ $job['attempts'] }}</td>
                            <td data-label="Taken" class="px-4 py-3 tabular-nums text-fg-muted">{{ gmdate('H:i:s', (int) $job['taken_at']) }} UTC,
                                {{ \App\Services\QueueBacklog::duration($now - (int) $job['taken_at']) }} ago</td>
                            <td class="px-4 py-3 text-right">@include('admin.partials.queue-stop', ['job' => $job])</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif

        <h2 class="mb-1 mt-8 text-lg font-semibold text-fg">Waiting</h2>
        <p class="mb-3 text-sm text-fg-muted">Each worker empties its queues in order, so setups and restarts go before usage checks and scheduled jobs. A
            security update checks its pull request every two minutes and each check counts as an attempt, so a high number there is normal.</p>
        @if ($waiting === [])
            <x-card>
                <p class="text-sm text-fg-muted">No jobs are waiting.</p>
            </x-card>
        @else
            <x-lifna::table caption="Jobs waiting for a worker">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="{{ $head }}">Job</th>
                        <th scope="col" class="{{ $head }}">Site or environment</th>
                        <th scope="col" class="{{ $head }}">Queue</th>
                        <th scope="col" class="{{ $head }}">Attempts</th>
                        <th scope="col" class="{{ $head }}">Starts</th>
                        <th scope="col" class="{{ $head }}"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($waiting as $job)
                        <tr>
                            <td data-primary class="px-4 py-3 font-medium text-fg">{{ \App\Services\QueueBacklog::jobLabel($job['job']) }}</td>
                            <td data-label="Site or environment" class="px-4 py-3">{{ $job['subject'] ?: '–' }}</td>
                            <td data-label="Queue" class="px-4 py-3 text-fg-muted">{{ $job['queue'] }}</td>
                            <td data-label="Attempts" class="px-4 py-3 tabular-nums text-fg-muted">{{ $job['attempts'] }}</td>
                            <td data-label="Starts" class="px-4 py-3 tabular-nums text-fg-muted">
                                {{ $job['due_at'] === null ? 'When a worker is free' : 'In ' . \App\Services\QueueBacklog::duration($job['due_at'] - $now) }}
                            </td>
                            <td class="px-4 py-3 text-right">@include('admin.partials.queue-stop', ['job' => $job])</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
    @endif

    <h2 class="mb-1 mt-8 text-lg font-semibold text-fg">On Pods</h2>
    <p class="mb-3 text-sm text-fg-muted">Each Pod runs one job at a time, so a long backup holds up everything else on that Pod.</p>
    @if ($podJobs->isEmpty())
        <x-card>
            <p class="text-sm text-fg-muted">No Pod has work.</p>
        </x-card>
    @else
        <x-lifna::table caption="Jobs on Pods">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="{{ $head }}">Operation</th>
                    <th scope="col" class="{{ $head }}">Pod</th>
                    <th scope="col" class="{{ $head }}">Environment</th>
                    <th scope="col" class="{{ $head }}">Status</th>
                    <th scope="col" class="{{ $head }}">Age</th>
                    <th scope="col" class="{{ $head }}"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($podJobs as $job)
                    <tr>
                        <td data-primary class="px-4 py-3 font-medium text-fg">{{ $job->operation }}</td>
                        <td data-label="Pod" class="px-4 py-3">{{ $job->server?->slug }}</td>
                        <td data-label="Environment" class="px-4 py-3">{{ \App\Services\QueueBacklog::environmentLabel($job->environment) ?: '–' }}</td>
                        <td data-label="Status" class="px-4 py-3"><x-badge :tone="$job->status === 'queued' ? 'neutral' : 'info'">{{ $job->status === 'queued' ? 'Waiting' : 'Running' }}</x-badge>
                        </td>
                        <td data-label="Age" class="px-4 py-3 tabular-nums text-fg-muted">
                            {{ \App\Services\QueueBacklog::duration((int) abs(now()->diffInSeconds($job->created_at))) }}</td>
                        <td class="px-4 py-3 text-right">
                            @if ($job->cancel_requested_at !== null)
                                <x-badge tone="warning">Stopping</x-badge>
                            @elseif ($job->operation !== \App\Services\PodAgentUpgradeService::OPERATION)
                                <form method="POST" action="{{ route('admin.queue.stop-pod-job', $job) }}"
                                    data-confirm="The job that asked for this step will see it fail. Stopping a restore, sync or move part-way can leave the site incomplete."
                                    data-confirm-title="Stop {{ $job->operation }}?" data-confirm-label="Stop">
                                    @csrf
                                    @method('DELETE')
                                    <x-button size="sm" variant="secondary" icon="lucide:square"
                                        aria-label="Stop {{ $job->operation }}">Stop</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
    @endif
</x-app-layout>
