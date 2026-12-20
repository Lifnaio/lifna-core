<x-app-layout :title="$site->name . ' · Variables'" :currentSite="$site">
    @php
        $isProject = $env === null;
        $scopeName = $isProject ? 'the project' : $env->name;
        $isStaged = !$isProject && $env->envVarsAreStaged();
        $pendingDiff = $isProject ? ['added' => [], 'changed' => [], 'removed' => []] : $env->envVarPendingDiff();
        $hasPending = !$isProject && $env->getPendingEnvVarsDecrypted() !== null;

        $exampleKey = $lockedLines[0]['key'] ?? ($inheritedRows[0]['key'] ?? 'STRIPE_SECRET_KEY');
    @endphp

    <x-page-header :title="$isProject ? 'Variables' : 'Settings'" :icon="$isProject ? 'lucide:key-round' : 'lucide:sliders-horizontal'" :breadcrumbs="$isProject
        ? [['label' => 'Sites', 'url' => route('sites.index')], ['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Variables']]
        : [
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
            ['label' => 'Settings', 'url' => route('environments.settings', [$site->slug, $env->slug])],
            ['label' => 'Variables'],
        ]">
        <x-slot:meta><span>Encrypted at rest. Drupal reads them with <code
                    class="rounded bg-subtle px-1 font-mono text-xs">getenv()</code>.</span></x-slot:meta>
    </x-page-header>

    @unless ($isProject)
        @include('environments.partials.settings-open', ['current' => 'variables'])
    @endunless

    <nav aria-label="Variable scope" data-env-var-scopes
        class="mb-6 flex max-w-full flex-wrap gap-1 rounded-xl border border-line bg-surface p-1 shadow-sm sm:w-fit">
        @foreach ($scopes as $scope)
            <a href="{{ $scope['url'] }}" @if ($scope['active']) aria-current="page" @endif data-scope="{{ $scope['key'] }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm font-medium transition-colors focus:outline-none focus:ring-2 focus:ring-accent/30 {{ $scope['active'] ? 'bg-accent-soft text-accent-fg' : 'text-fg-muted hover:bg-subtle hover:text-fg' }}">
                <iconify-icon icon="{{ $scope['key'] === 'project' ? 'lucide:folder' : 'lucide:git-branch' }}"
                    class="text-base {{ $scope['active'] ? 'text-accent-fg' : 'text-fg-subtle' }}"></iconify-icon>
                {{ $scope['label'] }}
                <span
                    class="rounded-full px-1.5 py-0.5 text-[11px] leading-none {{ $scope['active'] ? 'bg-accent-soft text-accent-fg' : 'bg-subtle text-fg-muted' }}">{{ $scope['count'] }}</span>
            </a>
        @endforeach
    </nav>

    @if ($isStaged)
        <section class="mb-6 flex flex-col gap-4 rounded-xl border border-warning-line bg-warning-soft p-5 sm:flex-row sm:items-start"
            data-env-var-banner="staged">
            <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg bg-warning-soft text-warning-fg">
                <iconify-icon class="text-xl" icon="lucide:hand"></iconify-icon>
            </span>
            <div class="min-w-0 flex-1">
                <p class="text-base font-semibold text-warning-fg">
                    {{ $hasPending ? 'Changes waiting to be applied' : 'Changes on ' . $env->name . ' are staged' }}</p>
                <p class="mt-0.5 text-sm text-warning-fg">{{ $env->name }} uses manual deploys, so saving stages a change. Nothing reaches the container
                    until
                    you apply it.</p>
                @if ($hasPending)
                    <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 font-mono text-xs text-warning-fg">
                        @foreach ($pendingDiff['added'] as $key)
                            <span>+ {{ $key }}</span>
                        @endforeach
                        @foreach ($pendingDiff['changed'] as $key)
                            <span>~ {{ $key }}</span>
                        @endforeach
                        @foreach ($pendingDiff['removed'] as $key)
                            <span>− {{ $key }}</span>
                        @endforeach
                    </p>
                @endif
            </div>
            @if ($hasPending)
                <div class="flex flex-shrink-0 flex-wrap gap-2">
                    <form method="POST" action="{{ route('environments.discard-pending-env-vars', [$site->slug, $env->slug]) }}"
                        onsubmit="return confirm('Discard staged variable changes?')">
                        @csrf
                        <x-button variant="secondary" size="sm">Discard</x-button>
                    </form>
                    <form method="POST" action="{{ route('environments.apply-pending-env-vars', [$site->slug, $env->slug]) }}">
                        @csrf
                        <x-button size="sm" icon="lucide:play">Apply &amp; restart</x-button>
                    </form>
                </div>
            @endif
        </section>
    @endif

    <div class="space-y-6 pb-24">
        @include('env-vars.partials.editor')

        <x-card title="Using them in Drupal" subtitle="Read a value in web/sites/default/settings.php.">
            <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100" data-env-var-snippet><code>$settings['example'] =
  getenv('{{ $exampleKey }}');</code></pre>
        </x-card>
    </div>

    <div id="env-var-toast" class="fixed bottom-6 right-6 z-50 hidden rounded-lg bg-slate-900 px-4 py-2 text-sm text-white shadow-lg" role="status"
        aria-live="polite"></div>

    @vite('resources/js/env-var-editor.js')
    @unless ($isProject)
        @include('environments.partials.settings-close')
    @endunless
</x-app-layout>
