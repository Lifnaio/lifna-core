@php
    $tabBase =
        'inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500';
    $tabActive = 'border-purple-700 text-purple-700';
    $tabInactive = 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-900';
@endphp
<div class="overflow-x-auto border-b border-slate-200" data-env-tabs>
    <nav class="flex min-w-max gap-4" aria-label="Environment sections">
        <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" @if ($current === 'overview') aria-current="page" @endif
            class="{{ $tabBase }} {{ $current === 'overview' ? $tabActive : $tabInactive }}">Overview</a>
        @if ($site->git_repository_url)
            <a href="{{ $site->git_repository_url }}" target="_blank" rel="noopener" aria-label="Open GitHub repository in a new tab"
                class="{{ $tabBase }} {{ $tabInactive }}">
                GitHub
                <iconify-icon icon="lucide:external-link" class="text-sm"></iconify-icon>
            </a>
        @else
            <span class="{{ $tabBase }} {{ $tabInactive }}">GitHub</span>
        @endif
        <a href="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
            data-feature-modal-url="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
            data-feature-modal-title="Database console — {{ $env->name }}" class="{{ $tabBase }} {{ $tabInactive }}">
            Database
        </a>
        <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
            data-feature-modal-url="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
            data-feature-modal-title="Drupal logs — {{ $env->name }}" class="{{ $tabBase }} {{ $tabInactive }}">
            Logs
        </a>
        @if (config('lifna.error_tracking.enabled'))
            <a href="{{ route('environments.issues', [$site->slug, $env->slug]) }}" class="{{ $tabBase }} {{ $tabInactive }}">Issues</a>
        @endif
        @if (config('lifna.performance.enabled'))
            <a href="{{ route('environments.performance', [$site->slug, $env->slug]) }}" @if ($current === 'performance') aria-current="page" @endif
                class="{{ $tabBase }} {{ $current === 'performance' ? $tabActive : $tabInactive }}">Performance</a>
        @endif
        <a href="{{ route('backups.index', [$site->slug, $env->slug]) }}" data-feature-modal-url="{{ route('backups.index', [$site->slug, $env->slug]) }}"
            data-feature-modal-title="Backups — {{ $env->name }}" class="{{ $tabBase }} {{ $tabInactive }}">
            Backups
        </a>
        <a href="{{ route('security-updates.index', $site->slug) }}" data-feature-modal-url="{{ route('security-updates.index', $site->slug) }}"
            data-feature-modal-title="Drupal updates — {{ $site->name }}" class="{{ $tabBase }} {{ $tabInactive }}">Security</a>
        <a href="{{ route('environments.settings', [$site->slug, $env->slug]) }}" @if ($current === 'settings') aria-current="page" @endif
            class="{{ $tabBase }} {{ $current === 'settings' ? $tabActive : $tabInactive }}" data-settings-tab>
            <iconify-icon icon="lucide:sliders-horizontal" class="mr-1.5 text-sm"></iconify-icon>
            Settings
        </a>
    </nav>
</div>
<script>
    // On phones the tab bar scrolls sideways, so bring the current tab into view.
    document.querySelector('[data-env-tabs] [aria-current="page"]')?.scrollIntoView({
        block: 'nearest',
        inline: 'center'
    });
</script>
