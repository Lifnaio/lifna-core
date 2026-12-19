{{-- Picks which log the page shows. In the Tools modal the links open the full Logs page. --}}
<nav class="flex flex-wrap gap-2" aria-label="Log files" data-log-sources>
    @foreach (\App\Services\EnvironmentLogService::SOURCES as $key => $meta)
        <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $key === 'drupal' ? null : $key]) }}"
            @if ($source === $key) aria-current="page" @endif @class([
                'inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500',
                'border-purple-200 bg-purple-50 text-purple-800' => $source === $key,
                'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:text-slate-900' =>
                    $source !== $key,
            ])>
            <iconify-icon icon="{{ $meta['icon'] }}" class="text-sm"></iconify-icon>
            {{ $meta['label'] }}
            @if ($modal && $source !== $key)
                <iconify-icon icon="lucide:arrow-up-right" class="text-xs text-slate-400"></iconify-icon>
            @endif
        </a>
    @endforeach
</nav>
