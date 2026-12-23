{{-- Picks which log the page shows. In the Tools modal the links open the full Logs page. --}}
<nav class="flex flex-wrap gap-2" aria-label="Log files" data-log-sources>
    @foreach (\App\Services\EnvironmentLogService::SOURCES as $key => $meta)
        <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $key === 'drupal' ? null : $key]) }}"
            @if ($source === $key) aria-current="page" @endif @class([
                'inline-flex min-h-9 items-center gap-1.5 rounded-control border px-3 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent',
                'border-accent-line bg-accent-soft text-accent-fg' => $source === $key,
                'border-line bg-surface text-fg-muted hover:border-line-control hover:text-fg' =>
                    $source !== $key,
            ])>
            <iconify-icon icon="{{ $meta['icon'] }}" class="text-sm"></iconify-icon>
            {{ $meta['label'] }}
            @if ($modal && $source !== $key)
                <iconify-icon icon="lucide:arrow-up-right" class="text-xs text-fg-subtle"></iconify-icon>
            @endif
        </a>
    @endforeach
</nav>
