@php
    $isProject = $env === null;
    $scopeName = $isProject ? 'the project' : $env->name;
    $isStaged = !$isProject && $env->envVarsAreStaged();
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

    $bulkAction = $isProject ? route('sites.bulk-env-vars', $site->slug) : route('environments.bulk-env-vars', [$site->slug, $env->slug]);
    $exportAction = $isProject ? route('sites.export-env-vars', $site->slug) : route('environments.export-env-vars', [$site->slug, $env->slug]);
    $previewAction = $isProject ? route('sites.preview-bulk-env-vars', $site->slug) : route('environments.preview-bulk-env-vars', [$site->slug, $env->slug]);
@endphp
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
                    <input type="checkbox" name="env_vars_inheritable" value="1" role="switch" aria-labelledby="env-sharing-label" data-env-sharing-toggle
                        class="peer sr-only" @checked($sharing)>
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
