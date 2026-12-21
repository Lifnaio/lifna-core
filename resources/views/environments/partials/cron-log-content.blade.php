<div class="space-y-4">
    <p class="text-xs text-fg-muted">{{ \App\Services\EnvironmentLogService::SOURCES['cron']['description'] }}</p>

    @if ($schedules->isEmpty())
        <x-empty-state icon="lucide:clock" title="No scheduled jobs"
            description="Add a scheduled job under Settings, Workers and jobs, to run a command on a timetable, such as drush cron.">
            <x-slot:action>
                <x-button variant="secondary" size="sm" :href="route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug])">Open workers and jobs</x-button>
            </x-slot:action>
        </x-empty-state>
    @else
        <ul class="divide-y divide-line rounded-xl border border-line">
            @foreach ($schedules as $schedule)
                <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                    <div class="min-w-0">
                        <p class="font-medium text-fg">{{ $schedule->name }}</p>
                        <p class="font-mono text-xs text-fg-muted">{{ $schedule->schedule }} · {{ $schedule->commandLine() }}</p>
                    </div>
                    <div class="flex items-center gap-2 text-xs text-fg-muted">
                        @if ($schedule->last_run_at)
                            <span title="{{ $schedule->last_run_at->toDateTimeString() }}">{{ $schedule->last_run_at->diffForHumans() }}</span>
                            <x-badge :tone="$schedule->last_run_ok ? 'success' : 'danger'">{{ $schedule->last_run_ok ? 'OK' : 'Failed' }}</x-badge>
                        @else
                            <x-badge tone="neutral">Not run yet</x-badge>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        @if (trim($cronLog) !== '')
            <x-code-log-viewer :log="$cronLog" filename="cron-{{ $env->slug }}.log" maxHeight="max-h-[60vh]" :highlightFirstError="false" />
        @endif
    @endif
</div>
