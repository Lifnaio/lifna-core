@php
    $isEveryQueue = trim((string) $worker->command) === \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND;
    $kind = $worker->type === 'queue' || $isEveryQueue ? 'Drupal queue worker' : 'Custom process';
    $listUrl = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $running = collect($processStates)->filter(fn($s) => $s === 'running')->count();
    $processWord = [
        'running' => ['success', 'Running'],
        'restarting' => ['warning', 'Restarting'],
        'exited' => ['danger', 'Stopped'],
        'dead' => ['danger', 'Stopped'],
        'created' => ['neutral', 'Starting'],
        'paused' => ['neutral', 'Paused'],
    ];
    $logSource = \Illuminate\Support\Str::slug($worker->name) . '-' . $env->slug . '.log';
@endphp
<x-app-layout :title="$worker->name . ' · ' . $site->name" :currentSite="$site">
    <x-page-header :title="$worker->name" :subtitle="$kind . ' on ' . $env->label()" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Workers and jobs', 'url' => $listUrl],
        ['label' => $worker->name],
    ]">
        <x-slot:actions>
            <x-lifna::button variant="secondary" size="sm" icon="lucide:pencil" :href="route('sites.workers.edit', [$site->slug, $worker->id])">Edit</x-lifna::button>
            @include('sites.partials.worker-actions', ['worker' => $worker, 'inHeader' => true])
        </x-slot:actions>
    </x-page-header>

    <div class="space-y-8" data-worker-show data-state="{{ $state['key'] }}">
        @if ($state['key'] === 'failed' || $state['key'] === 'restarting')
            <x-lifna::alert tone="danger" :live="false" :title="$state['key'] === 'failed' ? $worker->name . ' has stopped' : $worker->name . ' keeps restarting'">
                The log below shows the last lines it printed before stopping. Fix the command, or deploy the fix, and Lifna starts it again.
            </x-lifna::alert>
        @elseif ($state['key'] === 'paused')
            <x-lifna::alert tone="info" :live="false" title="Paused">Nothing runs until you resume it. Its settings are kept.</x-lifna::alert>
        @elseif ($state['key'] === 'unsupported')
            <x-lifna::alert tone="info" :live="false" title="This server does not run workers yet">Scheduled jobs still run on
                {{ $env->label() }}.</x-lifna::alert>
        @endif

        <x-lifna::stats :items="[
                                            ['label' => 'Status', 'mono' => false, 'value' => $state['label']],
                                            ['label' => 'Processes', 'value' => $worker->enabled ? $running . ' of ' . $worker->processes : (string) $worker->processes, 'hint' => $worker->enabled ? 'running' : 'when resumed'],
                                            ['label' => 'Restart delay', 'value' => $worker->sleep . ' s', 'hint' => 'after it exits'],
                                            ['label' => $worker->type === 'queue' ? 'Time limit' : 'Added', 'value' => $worker->type === 'queue' ? ($worker->time_limit > 0 ? $worker->time_limit . ' s' : 'None') : $worker->created_at?->format('j M Y') ?? '—', 'hint' => $worker->type === 'queue' ? 'per queue run' : null],
                                        ]" />

        <section aria-labelledby="runs-h">
            <h2 id="runs-h" class="mb-3 text-sm font-semibold text-fg">What runs</h2>
            <x-lifna::log-viewer :log="$worker->commandLine()" source="{{ $env->label() }} · project root" :compact="true" maxHeight="max-h-40" />
            @if ($isEveryQueue)
                <p class="mt-2 text-xs text-fg-muted">Runs every Drupal queue in turn, including ones modules add later.</p>
            @endif
        </section>

        @if ($worker->enabled && $processStates !== [])
            <section aria-labelledby="processes-h">
                <h2 id="processes-h" class="mb-3 text-sm font-semibold text-fg">Processes</h2>
                <ul class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-worker-processes>
                    @foreach ($processStates as $number => $processState)
                        @php [$tone, $word] = $processWord[$processState] ?? ['neutral', ucfirst($processState)]; @endphp
                        <li class="flex items-center justify-between gap-3 px-4 py-3 text-sm">
                            <span class="text-fg">Process {{ $number }}</span>
                            <span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot :tone="$tone"
                                    :label="$word" />{{ $word }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section aria-labelledby="logs-h">
            <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h2 id="logs-h" class="text-sm font-semibold text-fg">Logs</h2>
                    <p class="text-xs text-fg-muted">The last 200 lines from each process. Secrets are hidden before they reach this page.</p>
                </div>
                <x-lifna::button variant="ghost" size="sm" icon="lucide:refresh-cw" :href="route('sites.workers.show', [$site->slug, $worker->id]) . '#logs-h'">Refresh</x-lifna::button>
            </div>
            @if ($logs['state'] === 'unavailable')
                <x-lifna::log-viewer :log="null" :source="$logSource" state="empty"
                    emptyMessage="This server does not run workers yet, so there are no logs." />
            @elseif ($logs['state'] === 'failed')
                <x-lifna::log-viewer :log="null" :source="$logSource" state="failed" failedMessage="The log could not be read: {{ $logs['output'] }}" />
            @else
                <x-lifna::log-viewer :log="$logs['output']" :source="$logSource" highlight="errors" maxHeight="max-h-[28rem]" :emptyMessage="$worker->enabled
                    ? 'No output yet. Lines appear here once the worker prints something.'
                    : 'Paused, so nothing is running and there is no new output.'" data-worker-log />
            @endif
        </section>

        <section aria-labelledby="changes-h">
            <h2 id="changes-h" class="mb-3 text-sm font-semibold text-fg">Recent changes</h2>
            @if ($changes->isEmpty())
                <p class="text-sm text-fg-muted">No changes recorded since it was added.</p>
            @else
                <x-lifna::timeline label="Recent changes to {{ $worker->name }}">
                    @foreach ($changes as $change)
                        <x-lifna::timeline-item :title="$change->message" :status="$change->status === 'failed' ? 'failed' : 'done'" :label="$change->status === 'failed' ? 'Failed' : 'Done'" :time="$change->created_at?->format('j M, H:i') . ' UTC'" :last="$loop->last" />
                    @endforeach
                </x-lifna::timeline>
            @endif
        </section>
    </div>
</x-app-layout>
