<x-app-layout :title="$site->name . ' · Variables'" :currentSite="$site">
    @php
        $isProject = $env === null;
        $scopeName = $isProject ? 'the project' : $env->name;
        $isStaged = !$isProject && $env->envVarsAreStaged();
        $pendingDiff = $isProject ? ['added' => [], 'changed' => [], 'removed' => []] : $env->envVarPendingDiff();
        $hasPending = !$isProject && $env->getPendingEnvVarsDecrypted() !== null;
        $sharing = $isProject || $env->env_vars_inheritable;

        $saveHint = match (true) {
            $isProject => 'Environments pick up changes on their next restart.',
            $isStaged => 'Saving stages the change until you apply it.',
            default => 'Saving restarts ' . $env->name . '.',
        };

        $inheritorText = match (count($inheritors)) {
            0 => 'No environment inherits from ' . $scopeName . ' yet. Environments created from it will.',
            1 => $inheritors[0] . ' uses these unless it sets its own value.',
            2 => $inheritors[0] . ' and ' . $inheritors[1] . ' use these unless they set their own value.',
            default => $inheritors[0] . ', ' . $inheritors[1] . ' and ' . (count($inheritors) - 2) . ' more use these unless they set their own value.',
        };

        $chain = [['label' => 'Project', 'url' => route('sites.env-vars', $site->slug), 'here' => $isProject, 'shares' => true]];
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
        $bulkAction = $isProject ? route('sites.bulk-env-vars', $site->slug) : route('environments.bulk-env-vars', [$site->slug, $env->slug]);
        $exportAction = $isProject ? route('sites.export-env-vars', $site->slug) : route('environments.export-env-vars', [$site->slug, $env->slug]);
        $previewAction = $isProject
            ? route('sites.preview-bulk-env-vars', $site->slug)
            : route('environments.preview-bulk-env-vars', [$site->slug, $env->slug]);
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
        <form method="POST" action="{{ $bulkAction }}" data-env-form data-preview-url="{{ $previewAction }}" data-export-url="{{ $exportAction }}"
            data-inherited-from="{{ json_encode((object) $inheritedFrom) }}" data-overridden-in="{{ json_encode((object) $overriddenIn) }}" class="min-w-0">
            @csrf
            <input type="hidden" name="replace" value="{{ $lockedLines === [] ? '1' : '0' }}" data-env-replace>

            <x-card>
                <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 id="env-vars-label" class="text-base font-semibold text-slate-900">
                                {{ $isProject ? 'Project variables' : 'Variables on ' . $env->name }}</h2>
                            <x-badge tone="neutral">{{ count($lockedLines) }} set</x-badge>
                        </div>
                        <p class="mt-1 max-w-3xl text-sm text-slate-500">
                            One <code class="rounded bg-slate-100 px-1 font-mono text-xs">KEY=value</code> per line. Paste a .env file as it is: comments,
                            quotes and <code class="rounded bg-slate-100 px-1 font-mono text-xs">export</code> are fine.
                        </p>
                    </div>
                </div>

                @if ($errors->bulk->any())
                    <x-alert tone="danger" title="Nothing was saved" class="mt-4" data-env-server-errors>
                        <ul class="list-inside list-disc space-y-0.5">
                            @foreach ($errors->bulk->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </x-alert>
                @endif

                <div class="relative mt-4 overflow-hidden rounded-xl bg-slate-900 font-mono text-sm leading-6 ring-1 ring-slate-800 focus-within:ring-2 focus-within:ring-purple-500"
                    data-env-editor>
                    <div class="pointer-events-none absolute inset-y-0 left-0 w-12 bg-slate-800/70" aria-hidden="true"></div>
                    <div class="relative min-h-[12rem] py-3">
                        <div data-env-rows aria-hidden="true" class="text-slate-100">
                            <div class="flex"><span class="w-12 shrink-0 select-none pr-4 text-right text-slate-500">1</span><span
                                    class="min-w-0 flex-1 px-4">&#8203;</span></div>
                        </div>
                        <label for="env-vars-text" class="sr-only">Variables, one KEY=value per line</label>
                        <textarea id="env-vars-text" name="env_text" aria-labelledby="env-vars-label" aria-describedby="env-vars-hint" spellcheck="false" autocapitalize="off"
                            autocomplete="off" data-env-text placeholder="STRIPE_SECRET_KEY=sk_live_..."
                            class="absolute inset-y-0 left-12 right-0 block resize-none overflow-hidden whitespace-pre-wrap break-all border-0 bg-transparent px-4 py-3 font-mono text-sm leading-6 text-transparent caret-white selection:bg-purple-500/40 placeholder:text-slate-600 focus:outline-none focus:ring-0"></textarea>
                    </div>

                    @if ($inheritedRows !== [])
                        <div class="border-t border-slate-800 bg-slate-950/40 py-2" data-env-inherited>
                            <p class="flex items-center gap-2 py-1 pl-16 pr-4 font-sans text-xs font-medium text-slate-400">
                                <iconify-icon icon="lucide:corner-down-right" class="text-sm"></iconify-icon>
                                Inherited · read only here
                            </p>
                            @foreach ($inheritedRows as $row)
                                <div class="group flex items-center" data-env-inherited-row="{{ $row['key'] }}">
                                    <span class="w-12 shrink-0 select-none pr-4 text-right text-slate-600">
                                        <iconify-icon icon="lucide:arrow-down" class="text-xs"></iconify-icon>
                                    </span>
                                    <span class="min-w-0 flex-1 truncate px-4 text-slate-500"><span
                                            class="text-amber-300/60">{{ $row['key'] }}</span>=<span>{{ $row['masked'] }}</span></span>
                                    <span
                                        class="mr-2 hidden shrink-0 rounded-full bg-slate-800 px-2 font-sans sm:inline text-[11px] leading-5 text-slate-400">{{ $row['note'] }}</span>
                                    <button type="button" data-env-override="{{ $row['key'] }}"
                                        class="mr-3 shrink-0 rounded-md px-2 font-sans text-xs font-semibold leading-5 text-purple-300 hover:bg-purple-500/20 hover:text-purple-200 focus:outline-none focus:ring-2 focus:ring-purple-500">
                                        Override
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if ($lockedLines !== [])
                        <div data-env-locked class="absolute inset-0 overflow-hidden bg-slate-900">
                            <div aria-hidden="true" class="pointer-events-none flex select-none py-3 blur-[3px]">
                                <div class="w-12 shrink-0 bg-slate-800/70 pr-4 text-right text-slate-500">
                                    @foreach ($lockedLines as $line)
                                        <div>{{ $loop->iteration }}</div>
                                    @endforeach
                                </div>
                                <div class="px-4">
                                    @foreach ($lockedLines as $line)
                                        <div><span class="text-amber-300">{{ $line['key'] }}</span><span class="text-slate-500">=</span><span
                                                class="text-emerald-300">{{ str_repeat('•', 12 + (($loop->index * 7) % 20)) }}</span></div>
                                    @endforeach
                                </div>
                            </div>
                            <div class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-slate-900/50 p-6 text-center font-sans">
                                <span class="flex h-10 w-10 items-center justify-center rounded-full bg-slate-800 text-slate-300 ring-1 ring-slate-700">
                                    <iconify-icon icon="lucide:eye-off" class="text-lg"></iconify-icon>
                                </span>
                                <p class="max-w-sm text-sm text-slate-200">
                                    {{ count($lockedLines) === 1 ? 'This variable' : 'These ' . count($lockedLines) . ' variables' }} might contain sensitive
                                    information. Reveal them to edit.</p>
                                <button type="button" data-env-reveal
                                    class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-purple-500 disabled:opacity-60">
                                    <iconify-icon icon="lucide:eye" class="text-base"></iconify-icon>Reveal and edit
                                </button>
                                <button type="button" data-env-skip class="text-xs text-slate-400 underline-offset-2 hover:text-slate-200 hover:underline">or
                                    add new variables without revealing</button>
                            </div>
                        </div>
                    @endif
                </div>

                <div data-env-errors aria-live="polite" class="mt-3 hidden rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800"></div>

                <p id="env-vars-hint" class="mt-3 flex items-start gap-2 text-xs text-slate-500" data-env-hint>
                    <iconify-icon icon="lucide:lock" class="mt-px text-sm text-slate-400"></iconify-icon>
                    <span><span
                            data-env-hint-text>{{ $lockedLines === [] ? 'Deleting a line removes that variable.' : 'Values only load when you reveal them.' }}</span>
                        {{ $saveHint }}</span>
                </p>

                @unless ($isProject)
                    <div class="mt-5 flex items-start justify-between gap-4 border-t border-slate-100 pt-5" data-env-sharing>
                        <div class="min-w-0">
                            <p id="env-sharing-label" class="text-sm font-medium text-slate-900">Let other environments inherit these</p>
                            <p data-env-sharing-on @class(['mt-0.5 text-sm text-slate-500', 'hidden' => !$sharing])>{{ $inheritorText }}</p>
                            <p data-env-sharing-off @class(['mt-0.5 text-sm text-slate-500', 'hidden' => $sharing])>Only {{ $env->name }} uses these.
                                Environments created from it start from the project's variables.</p>
                        </div>
                        <label class="relative inline-flex shrink-0 cursor-pointer items-center">
                            <input type="hidden" name="env_vars_inheritable" value="0">
                            <input type="checkbox" name="env_vars_inheritable" value="1" role="switch" aria-labelledby="env-sharing-label"
                                data-env-sharing-toggle class="peer sr-only" @checked($sharing)>
                            <span
                                class="h-6 w-11 rounded-full bg-slate-200 transition-colors after:absolute after:left-0.5 after:top-0.5 after:h-5 after:w-5 after:rounded-full after:bg-white after:shadow after:transition-transform peer-checked:bg-purple-700 peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500 peer-focus-visible:ring-offset-2"></span>
                        </label>
                    </div>
                @endunless
            </x-card>

            <div data-env-unsaved role="status" aria-live="polite"
                class="fixed bottom-6 left-1/2 z-40 hidden -translate-x-1/2 items-center gap-4 rounded-xl bg-slate-900 py-2.5 pl-4 pr-2.5 text-sm text-white shadow-xl shadow-slate-900/30">
                <span class="flex items-center gap-2">
                    <iconify-icon icon="lucide:circle-alert" class="text-lg text-amber-400" data-env-unsaved-icon></iconify-icon>
                    <span data-env-unsaved-text>Unsaved changes</span>
                </span>
                <span class="flex items-center gap-2">
                    <button type="button" data-env-reset
                        class="rounded-lg border border-slate-700 px-3 py-1.5 text-sm font-semibold text-slate-100 transition-colors hover:bg-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-400">
                        Reset
                    </button>
                    <x-button size="sm" class="!px-4 !text-sm" data-env-save>Save</x-button>
                </span>
            </div>
        </form>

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
