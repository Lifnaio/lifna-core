@php
    $recentCommands = $env
        ->actions()
        ->where('type', \App\Services\ConsoleCommandService::ACTION_TYPE)
        ->with('user')
        ->take(10)
        ->get();
@endphp
<div class="space-y-6" data-environment-tools>
    @include('environments.partials.tool-tile', [
        'id' => 'console',
        'icon' => 'lucide:terminal',
        'title' => 'Open the console',
        'summary' => 'Run Drush, Composer and shell commands on ' . $env->label(),
        'opens' => $consoleOpens,
    ])

    <section aria-labelledby="commands-h">
        <h2 id="commands-h" class="mb-3 text-sm font-semibold text-fg">Recent commands</h2>
        @if ($recentCommands->isEmpty())
            <p class="rounded-card border border-line bg-surface px-4 py-3 text-fg-muted">No commands have been run on {{ $env->label() }} yet.</p>
        @else
            <x-lifna::table caption="Recent commands on {{ $env->label() }}" data-recent-commands>
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Command</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Result</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Run by</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($recentCommands as $command)
                        @php
                            [$commandTone, $commandState] = match ($command->status) {
                                'success' => ['success', 'Finished'],
                                'failed' => ['danger', 'Failed'],
                                'pending', 'running' => ['running', 'Running'],
                                default => ['neutral', ucfirst((string) $command->status)],
                            };
                        @endphp
                        <tr>
                            <td data-primary class="px-4 py-2.5"><a href="{{ route('actions.show', [$site->slug, $command->id]) }}"
                                    class="break-all font-mono text-xs text-fg hover:underline hover:underline-offset-4">{{ str($command->title)->after('Command: ') }}</a>
                            </td>
                            <td data-label="Result" class="px-4 py-2.5"><span class="inline-flex items-center gap-1.5 text-fg"><x-lifna::status-dot :tone="$commandTone"
                                        :label="$commandState" />{{ $commandState }}</span></td>
                            <td data-label="Run by" class="px-4 py-2.5 text-fg-muted">{{ $command->user?->name ?? 'Lifna' }}</td>
                            <td data-label="When" class="whitespace-nowrap px-4 py-2.5 text-fg-muted">{{ $command->created_at->diffForHumans() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
        <p class="mt-2 text-xs text-fg-muted">Commands are recorded here. Their output isn't kept, so copy or download it from the console if you need it.</p>
    </section>
</div>
