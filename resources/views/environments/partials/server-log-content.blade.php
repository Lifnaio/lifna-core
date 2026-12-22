@php
    $file = \App\Services\EnvironmentLogService::FILES[$source];
    $meta = \App\Services\EnvironmentLogService::SOURCES[$source];
@endphp
<div class="space-y-4">
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs text-fg-muted">{{ $meta['description'] }} Last {{ $lines }} lines of
            <code class="bg-subtle px-1 rounded font-mono">{{ $file }}</code> on <strong class="text-fg-muted">{{ $env->name }}</strong>.
        </p>
        <div class="flex items-center gap-1 text-xs" aria-label="Lines to show">
            @foreach (\App\Services\EnvironmentLogService::LINE_CHOICES as $choice)
                <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $source, 'lines' => $choice]) }}"
                    @if ($choice === $lines) aria-current="true" @endif @class([
                        'rounded-md px-2 py-1 font-medium',
                        'bg-fg text-fg-inverse' => $choice === $lines,
                        'text-fg-muted hover:bg-subtle' => $choice !== $lines,
                    ])>{{ $choice }}</a>
            @endforeach
        </div>
    </div>

    @if ($server['state'] === 'not_recording')
        <x-alert tone="neutral" title="Not recording yet">
            <p>{{ $env->name }} runs on an older Lifna runner that doesn't keep web server logs. They start recording once the environment moves to the
                latest
                runner.</p>
        </x-alert>
    @elseif ($server['state'] === 'failed')
        <div class="bg-danger-soft border border-danger-line rounded-card p-4 text-sm text-danger-fg">
            <p class="font-medium mb-2 flex items-center gap-1.5">
                <iconify-icon icon="lucide:alert-triangle" class="text-base"></iconify-icon>
                Could not read the {{ strtolower($meta['label']) }} log
            </p>
            <x-lifna::log-viewer :log="$server['output'] ?: 'No output.'" source="{{ $source }}-log-error.txt" maxHeight="max-h-64" highlight="first-error" />
        </div>
    @elseif (trim($server['output']) === '')
        <x-empty-state icon="lucide:file-text" title="Nothing logged yet" description="The web server hasn't written to this log since it last started." />
    @else
        <x-lifna::log-viewer :log="$server['output']" source="{{ $source }}-{{ $env->slug }}.log" maxHeight="max-h-[65vh]" :highlight="($source === 'error') ? 'first-error' : 'none'" />
    @endif
</div>
