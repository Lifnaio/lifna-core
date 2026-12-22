{{-- One table of runs plus the selected run's output, shared by scheduled jobs and Lifna's own cron.
     Each run: ['id', 'started' (Carbon), 'trigger', 'duration', 'status' (succeeded|failed|skipped|running), 'output'] --}}
@php
    $tones = ['succeeded' => ['success', 'Succeeded'], 'failed' => ['danger', 'Failed'], 'skipped' => ['neutral', 'Skipped'], 'running' => ['info', 'Running']];
    $shown = request()->boolean('all') ? $runs : array_slice($runs, 0, 10);
@endphp
@if ($selected)
    <section aria-labelledby="output-h">
        <h2 id="output-h" class="mb-3 scroll-mt-20 text-sm font-semibold text-fg">{{ $selectedId === ($runs[0]['id'] ?? null) ? 'Latest output' : 'Output' }}
            <span class="font-normal text-fg-muted">· {{ $selected['started']->format('j M, H:i') }} UTC</span>
        </h2>
        <x-lifna::log-viewer :log="$selected['output']" :source="$logSource . '-' . $selected['started']->format('Ymd-Hi') . '.log'" :state="$selected['status'] === 'running' ? 'streaming' : null" highlight="first-error" maxHeight="max-h-[28rem]"
            emptyMessage="This run printed nothing." data-run-output />
    </section>
@endif

<section aria-labelledby="history-h" data-run-history>
    <h2 id="history-h" class="mb-3 text-sm font-semibold text-fg">Run history</h2>
    @if ($runs === [])
        <x-lifna::card padding="p-0">
            <x-lifna::empty-state :level="3" icon="lucide:history" title="No runs yet" :description="$emptyText" />
        </x-lifna::card>
    @else
        <x-lifna::table caption="Runs, newest first">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Started</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Result</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Took</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($shown as $run)
                    @php
                        [$tone, $word] = $tones[$run['status']] ?? ['neutral', ucfirst($run['status'])];
                        $isSelected = $selectedId === $run['id'];
                    @endphp
                    <tr @class(['bg-subtle/70' => $isSelected]) data-run-row="{{ $run['id'] }}" data-status="{{ $run['status'] }}">
                        <td data-primary class="px-4 py-2.5">
                            <a href="{{ $runUrl($run['id']) }}#output-h" @if ($isSelected) aria-current="true" @endif
                                class="font-medium text-fg underline-offset-2 hover:underline focus-visible:underline">{{ $run['started']->format('j M, H:i') }}</a>
                            <span class="block text-xs text-fg-muted">{{ $run['trigger'] }}</span>
                        </td>
                        <td data-label="Result" class="px-4 py-2.5"><span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$tone"
                                    :label="$word" />{{ $word }}</span></td>
                        <td data-label="Took" class="px-4 py-2.5 font-mono text-xs tabular-nums text-fg-muted">{{ $run['duration'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-fg-muted">
            <p>Pick a run to read its output. Times are in UTC, and the last {{ \App\Models\EnvironmentWorkerRun::KEEP_PER_WORKER }} runs are kept.</p>
            @if (count($runs) > count($shown))
                <x-lifna::link :href="request()->fullUrlWithQuery(['all' => 1]) . '#history-h'">Show all {{ count($runs) }} runs</x-lifna::link>
            @endif
        </div>
    @endif
</section>
