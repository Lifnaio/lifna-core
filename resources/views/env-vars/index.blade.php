<x-app-layout :title="$site->name . ' · Variables'" :currentSite="$site">
    @php
        $isProject = $env === null;
        $scopeName = $isProject ? 'the project' : $env->name;
        $isStaged = !$isProject && $env->envVarsAreStaged();
        $pendingDiff = $isProject ? ['added' => [], 'changed' => [], 'removed' => []] : $env->envVarPendingDiff();
        $hasPending = !$isProject && $env->getPendingEnvVarsDecrypted() !== null;

        $chain = [['label' => 'Project', 'url' => route('sites.settings', $site->slug) . '#variables', 'here' => $isProject, 'shares' => true]];
        if ($isProject) {
            $chain[] = [
                'label' => 'Parent environment',
                'url' => null,
                'here' => false,
                'shares' => true,
                'hint' => 'When an environment was created from another',
            ];
            $chain[] = ['label' => 'Each environment', 'url' => null, 'here' => false, 'shares' => true, 'hint' => 'Its own value wins'];
        } else {
            foreach ($env->ancestorChain() as $ancestor) {
                $chain[] = [
                    'label' => $ancestor->name,
                    'url' => route('environments.env-vars', [$site->slug, $ancestor->slug]),
                    'here' => false,
                    'shares' => $ancestor->env_vars_inheritable,
                    'hint' => $ancestor->env_vars_inheritable ? null : 'Keeps its variables to itself',
                ];
            }
            $chain[] = ['label' => $env->name, 'url' => null, 'here' => true, 'shares' => true];
        }

        $legendFrom = $isProject ? null : collect($env->inheritableAncestors())->last()?->name ?? 'project';
        $legendTo = $inheritors[0] ?? null;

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
                    class="rounded bg-slate-100 px-1 font-mono text-xs">getenv()</code>.</span></x-slot:meta>
    </x-page-header>

    @unless ($isProject)
        @include('environments.partials.settings-open', ['current' => 'variables'])
    @endunless

    <nav aria-label="Variable scope" data-env-var-scopes
        class="mb-6 flex max-w-full flex-wrap gap-1 rounded-xl border border-slate-200 bg-white p-1 shadow-sm sm:w-fit">
        @foreach ($scopes as $scope)
            <a href="{{ $scope['url'] }}" @if ($scope['active']) aria-current="page" @endif data-scope="{{ $scope['key'] }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm font-medium transition-colors focus:outline-none focus:ring-2 focus:ring-purple-500/30 {{ $scope['active'] ? 'bg-purple-50 text-purple-800' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900' }}">
                <iconify-icon icon="{{ $scope['key'] === 'project' ? 'lucide:folder' : 'lucide:git-branch' }}"
                    class="text-base {{ $scope['active'] ? 'text-purple-700' : 'text-slate-400' }}"></iconify-icon>
                {{ $scope['label'] }}
                <span
                    class="rounded-full px-1.5 py-0.5 text-[11px] leading-none {{ $scope['active'] ? 'bg-purple-100 text-purple-800' : 'bg-slate-100 text-slate-500' }}">{{ $scope['count'] }}</span>
            </a>
        @endforeach
    </nav>

    @if ($isStaged)
        <section class="mb-6 flex flex-col gap-4 rounded-xl border border-amber-200 bg-amber-50 p-5 sm:flex-row sm:items-start" data-env-var-banner="staged">
            <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700">
                <iconify-icon class="text-xl" icon="lucide:hand"></iconify-icon>
            </span>
            <div class="min-w-0 flex-1">
                <p class="text-base font-semibold text-amber-950">
                    {{ $hasPending ? 'Changes waiting to be applied' : 'Changes on ' . $env->name . ' are staged' }}</p>
                <p class="mt-0.5 text-sm text-amber-800">{{ $env->name }} uses manual deploys, so saving stages a change. Nothing reaches the container until
                    you apply it.</p>
                @if ($hasPending)
                    <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 font-mono text-xs text-amber-800">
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

    <div class="grid gap-6 pb-24 lg:grid-cols-[minmax(0,1fr),340px]">
        @include('env-vars.partials.editor')

        <aside class="min-w-0 space-y-5">
            <x-card title="How inheritance works" subtitle="Later layers win when names match.">
                <ol class="space-y-0">
                    @foreach ($chain as $i => $step)
                        <li class="relative flex gap-3 pb-4 last:pb-0">
                            @if (!$loop->last)
                                <span class="absolute left-[11px] top-6 h-[calc(100%-1rem)] w-px bg-slate-200" aria-hidden="true"></span>
                            @endif
                            <span
                                class="relative z-10 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $step['here'] ? 'bg-purple-700 text-white' : ($step['shares'] ? 'bg-slate-100 text-slate-600' : 'bg-slate-50 text-slate-300 ring-1 ring-dashed ring-slate-200') }}">{{ $i + 1 }}</span>
                            <div class="min-w-0 pt-0.5">
                                <p
                                    class="text-sm {{ $step['here'] ? 'font-semibold text-purple-800' : ($step['shares'] ? 'font-medium text-slate-800' : 'text-slate-400 line-through') }}">
                                    @if ($step['url'] && !$step['here'])
                                        <a href="{{ $step['url'] }}" class="hover:text-purple-700 hover:underline">{{ $step['label'] }}</a>
                                    @else
                                        {{ $step['label'] }}
                                    @endif
                                    @if ($step['here'])
                                        <span class="ml-1 text-xs font-normal text-purple-600">you are here</span>
                                    @endif
                                </p>
                                @if (!empty($step['hint']))
                                    <p class="text-xs text-slate-500">{{ $step['hint'] }}</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-card>

            <x-card title="Flags in the editor">
                <ul class="space-y-2.5 text-sm text-slate-600">
                    @unless ($isProject)
                        <li class="flex items-start gap-2">
                            <span class="mt-0.5 shrink-0 rounded-full bg-purple-500/15 px-2 text-[11px] font-medium leading-5 text-purple-700">overrides
                                {{ $legendFrom }}</span>
                            <span>{{ $env->name }} sets its own value instead of the inherited one.</span>
                        </li>
                    @endunless
                    @if ($legendTo)
                        <li class="flex items-start gap-2">
                            <span class="mt-0.5 shrink-0 rounded-full bg-slate-100 px-2 text-[11px] font-medium leading-5 text-slate-600">overridden in
                                {{ $legendTo }}</span>
                            <span>An environment that inherits this one has its own value.</span>
                        </li>
                    @endif
                </ul>
            </x-card>

            <x-card title="Using them in Drupal" subtitle="Read a value in web/sites/default/settings.php.">
                <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100" data-env-var-snippet><code>$settings['example'] =
  getenv('{{ $exampleKey }}');</code></pre>
            </x-card>
        </aside>
    </div>

    <div id="env-var-toast" class="fixed bottom-6 right-6 z-50 hidden rounded-lg bg-slate-900 px-4 py-2 text-sm text-white shadow-lg" role="status"
        aria-live="polite"></div>

    @vite('resources/js/env-var-editor.js')
    @unless ($isProject)
        @include('environments.partials.settings-close')
    @endunless
</x-app-layout>
