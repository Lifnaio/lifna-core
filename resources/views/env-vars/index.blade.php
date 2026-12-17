<x-app-layout :title="$site->name . ' · Variables'" :currentSite="$site">
    @php
        $isProject = $env === null;
        $scopeName = $isProject ? 'the project' : $env->name;
        $isStaged = !$isProject && $env->envVarsAreStaged();
        $pendingDiff = $isProject ? ['added' => [], 'changed' => [], 'removed' => []] : $env->envVarPendingDiff();
        $hasPending = !$isProject && $env->getPendingEnvVarsDecrypted() !== null;

        $banner = match (true) {
            $isProject => [
                'box' => 'border-purple-200 bg-purple-50',
                'icon' => 'bg-purple-100 text-purple-700',
                'title' => 'text-purple-950',
                'text' => 'text-purple-800',
                'glyph' => 'lucide:layers',
                'heading' => 'Shared by every environment',
                'detail' =>
                    'Project variables apply everywhere unless an environment sets its own value. Each environment picks up changes on its next restart or deploy.',
            ],
            $isStaged => [
                'box' => 'border-amber-200 bg-amber-50',
                'icon' => 'bg-amber-100 text-amber-700',
                'title' => 'text-amber-950',
                'text' => 'text-amber-800',
                'glyph' => 'lucide:hand',
                'heading' => $hasPending ? 'Changes waiting to be applied' : 'Changes on ' . $env->name . ' are staged',
                'detail' => $env->name . ' uses manual deploys, so saving stages a change. Nothing reaches the container until you apply it.',
            ],
            default => [
                'box' => 'border-slate-200 bg-white',
                'icon' => 'bg-slate-100 text-slate-600',
                'title' => 'text-slate-900',
                'text' => 'text-slate-600',
                'glyph' => 'lucide:refresh-cw',
                'heading' => 'Saving restarts ' . $env->name,
                'detail' => 'Values set here override the project for this environment only. The container restarts automatically after each change.',
            ],
        };

        $saveHint = match (true) {
            $isProject => 'Environments pick this up on their next restart.',
            $isStaged => 'Staged until you apply it.',
            default => 'Restarts ' . $env->name . ' to apply.',
        };

        $removeConfirm = $isProject
            ? fn(string $key): string => "Remove project variable {$key}? Environments without their own value lose it on their next restart."
            : fn(string $key): string => "Remove {$key} from {$env->name}? An inherited value, if any, takes over.";

        $chain = [['label' => 'Project', 'url' => route('sites.env-vars', $site->slug), 'here' => $isProject]];
        if ($isProject) {
            $chain[] = ['label' => 'Parent environment', 'url' => null, 'here' => false, 'hint' => 'When an environment was branched from another'];
            $chain[] = ['label' => 'Each environment', 'url' => null, 'here' => false, 'hint' => 'Its own value wins'];
        } else {
            foreach ($env->ancestorChain() as $ancestor) {
                $chain[] = ['label' => $ancestor->name, 'url' => route('environments.env-vars', [$site->slug, $ancestor->slug]), 'here' => false];
            }
            $chain[] = ['label' => $env->name, 'url' => null, 'here' => true];
        }

        $exampleKey = $ownRows[0]['key'] ?? ($inheritedRows[0]['key'] ?? 'STRIPE_SECRET_KEY');
        $formHeading = $editKey ? ($editIsOverride ? 'Override ' : 'Edit ') . $editKey : 'Add a variable';
        $bulkOpen = $errors->bulk->any() || request('mode') === 'bulk';
        $bulkAction = $isProject ? route('sites.bulk-env-vars', $site->slug) : route('environments.bulk-env-vars', [$site->slug, $env->slug]);
        $exportAction = $isProject ? route('sites.export-env-vars', $site->slug) : route('environments.export-env-vars', [$site->slug, $env->slug]);
        $bulkPreviewAction = $isProject
            ? route('sites.preview-bulk-env-vars', $site->slug)
            : route('environments.preview-bulk-env-vars', [$site->slug, $env->slug]);
        $inputClass = 'w-full rounded-lg border-slate-300 font-mono text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700';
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

    <section class="mb-6 flex flex-col gap-4 rounded-xl border p-5 sm:flex-row sm:items-start {{ $banner['box'] }}"
        data-env-var-banner="{{ $isProject ? 'project' : ($isStaged ? 'staged' : 'auto') }}">
        <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg {{ $banner['icon'] }}">
            <iconify-icon class="text-xl" icon="{{ $banner['glyph'] }}"></iconify-icon>
        </span>
        <div class="min-w-0 flex-1">
            <p class="text-base font-semibold {{ $banner['title'] }}">{{ $banner['heading'] }}</p>
            <p class="mt-0.5 text-sm {{ $banner['text'] }}">{{ $banner['detail'] }}</p>
            @if ($hasPending)
                <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 font-mono text-xs {{ $banner['text'] }}">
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

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr),360px]">
        <div class="min-w-0 space-y-5">
            <x-card :title="$isProject ? 'Project variables' : 'Set on ' . $env->name" :subtitle="$isProject ? 'Every environment inherits these.' : 'Only ' . $env->name . ' uses these values.'" padding="p-0">
                @if (empty($ownRows))
                    <x-empty-state icon="lucide:key-round" :title="$isProject ? 'No project variables yet' : 'Nothing set on ' . $env->name . ' yet'" :description="$isProject ? 'Add a value once and every environment inherits it.' : 'Add a variable below, or override an inherited one.'" />
                @else
                    <ul class="divide-y divide-slate-100 border-t border-slate-100" data-env-var-list="own">
                        @foreach ($ownRows as $row)
                            @include('env-vars.partials.row')
                        @endforeach
                    </ul>
                @endif
            </x-card>

            @if (!$isProject)
                <x-card title="Inherited" :subtitle="empty($inheritedRows)
                    ? 'Nothing inherited from the project or a parent environment.'
                    : 'Read-only here. Override one to give ' . $env->name . ' its own value.'" padding="p-0">
                    @if (!empty($inheritedRows))
                        <ul class="divide-y divide-slate-100 border-t border-slate-100" data-env-var-list="inherited">
                            @foreach ($inheritedRows as $row)
                                @include('env-vars.partials.row')
                            @endforeach
                        </ul>
                    @endif
                </x-card>
            @endif

            <x-card id="env-var-form-card">
                <x-slot:title><span id="env-var-form-heading"
                        data-single-heading="{{ $formHeading }}">{{ $bulkOpen ? 'Paste variables' : $formHeading }}</span></x-slot:title>
                <x-slot:actions>
                    <div role="tablist" aria-label="Editor mode" class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs font-semibold">
                        @foreach (['single' => ['One variable', 'lucide:plus'], 'bulk' => ['Paste .env', 'lucide:clipboard-paste']] as $mode => [$label, $glyph])
                            <a href="{{ $mode === 'bulk' ? url()->current() . '?mode=bulk' : url()->current() }}" role="tab"
                                data-env-mode-tab="{{ $mode }}" aria-selected="{{ ($mode === 'bulk') === $bulkOpen ? 'true' : 'false' }}"
                                class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 focus:outline-none focus:ring-2 focus:ring-purple-500/30 aria-selected:bg-white aria-selected:text-purple-800 aria-selected:shadow-sm text-slate-600 hover:text-slate-900">
                                <iconify-icon icon="{{ $glyph }}" class="text-sm"></iconify-icon>{{ $label }}
                            </a>
                        @endforeach
                    </div>
                </x-slot:actions>

                <div data-env-mode-panel="single" @class(['hidden' => $bulkOpen])>
                    <form id="env-var-form" method="POST" action="{{ $formAction }}" class="space-y-4">
                        @csrf
                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <label for="env-var-key" class="mb-1 block text-xs font-medium text-slate-700">Name</label>
                                <input type="text" name="key" id="env-var-key" value="{{ $editKey }}" placeholder="STRIPE_SECRET_KEY" required
                                    pattern="[A-Z][A-Z0-9_]*" @readonly($editKey) aria-describedby="env-var-key-hint" class="{{ $inputClass }}">
                                <p id="env-var-key-hint" class="mt-1 text-xs text-slate-500">UPPER_SNAKE_CASE. Re-using a name replaces its value.</p>
                            </div>
                            <div>
                                <label for="env-var-value" class="mb-1 block text-xs font-medium text-slate-700">Value</label>
                                <input type="password" name="value" id="env-var-value"
                                    placeholder="{{ $editKey ? 'New value (current is encrypted)' : 'sk_test_...' }}" required autocomplete="new-password"
                                    aria-describedby="env-var-value-hint" class="{{ $inputClass }}">
                                <p id="env-var-value-hint" class="mt-1 flex items-center gap-1 text-xs text-slate-500">
                                    <iconify-icon icon="lucide:lock" class="text-xs"></iconify-icon>
                                    Stored encrypted at rest.
                                </p>
                            </div>
                        </div>
                        <div class="flex flex-col gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-xs text-slate-500" data-env-var-save-hint>{{ $saveHint }}</p>
                            <div class="flex justify-end gap-2">
                                <a href="{{ url()->current() }}" id="env-var-cancel"
                                    class="{{ $editKey ? '' : 'hidden' }} inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-purple-500/30">Cancel</a>
                                <x-button>Save variable</x-button>
                            </div>
                        </div>
                    </form>
                </div>

                <div data-env-mode-panel="bulk" @class(['hidden' => !$bulkOpen])>
                    <form id="env-bulk-form" method="POST" action="{{ $bulkAction }}" data-preview-url="{{ $bulkPreviewAction }}" class="space-y-4">
                        @csrf
                        <p class="text-sm text-slate-600">
                            Add variables in the format <code
                                class="rounded border border-slate-200 bg-slate-50 px-1 font-mono text-xs text-slate-800">KEY=value</code>,
                            each on a new line. Comments, blank lines, quotes and <code class="font-mono text-xs">export</code> are fine, so you can paste a
                            .env file as it is.
                        </p>

                        @if ($errors->bulk->any())
                            <x-alert tone="danger" title="Nothing was saved" data-env-bulk-server-errors>
                                <ul class="list-inside list-disc space-y-0.5">
                                    @foreach ($errors->bulk->all() as $message)
                                        <li>{{ $message }}</li>
                                    @endforeach
                                </ul>
                            </x-alert>
                        @endif

                        <div class="relative" data-env-bulk-editor>
                            <div
                                class="flex max-h-[28rem] overflow-hidden rounded-lg bg-slate-950 shadow-inner ring-1 ring-slate-900/10 focus-within:ring-2 focus-within:ring-purple-500">
                                <div aria-hidden="true" data-env-bulk-gutter
                                    class="select-none overflow-hidden bg-slate-900 px-3 py-3 text-right font-mono text-sm leading-6 text-slate-500">
                                    @for ($n = 1; $n <= 8; $n++)
                                        <div>{{ $n }}</div>
                                    @endfor
                                </div>
                                <label for="env-bulk-text" class="sr-only">Variables, one KEY=value per line</label>
                                <textarea id="env-bulk-text" name="env_text" rows="8" wrap="off" spellcheck="false" autocomplete="off" autocapitalize="off" data-env-bulk-text
                                    placeholder="# Paste from a .env file&#10;STRIPE_SECRET_KEY=sk_live_...&#10;MAILCHIMP_API_KEY=&quot;abc123-us1&quot;"
                                    class="min-h-[12rem] flex-1 resize-y border-0 bg-transparent px-4 py-3 font-mono text-sm leading-6 text-slate-100 placeholder:text-slate-600 focus:ring-0"></textarea>
                            </div>
                            @if (!empty($ownRows))
                                <div data-env-bulk-locked class="absolute inset-0 overflow-hidden rounded-lg bg-slate-950">
                                    <div aria-hidden="true" class="pointer-events-none flex select-none blur-[3px]">
                                        <div class="bg-slate-900 px-3 py-3 text-right font-mono text-sm leading-6 text-slate-500">
                                            @foreach ($ownRows as $row)
                                                <div>{{ $loop->iteration }}</div>
                                            @endforeach
                                        </div>
                                        <div class="px-4 py-3 font-mono text-sm leading-6">
                                            @foreach ($ownRows as $row)
                                                <div><span class="text-amber-300">{{ $row['key'] }}</span><span class="text-slate-500">=</span><span
                                                        class="text-emerald-400">{{ str_repeat('•', 12 + (($loop->index * 7) % 20)) }}</span></div>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-slate-950/40 p-6 text-center">
                                        <p class="text-sm text-slate-100">
                                            {{ count($ownRows) === 1 ? 'This variable' : 'These ' . count($ownRows) . ' variables' }} might contain
                                            sensitive information.</p>
                                        <button type="button" data-env-bulk-reveal data-url="{{ $exportAction }}"
                                            class="inline-flex items-center gap-2 rounded-lg border border-slate-600 bg-slate-800 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-700 focus:outline-none focus:ring-2 focus:ring-purple-500">
                                            <iconify-icon icon="lucide:eye" class="text-base"></iconify-icon>Reveal secrets
                                        </button>
                                        <button type="button" data-env-bulk-skip
                                            class="text-xs text-slate-400 underline-offset-2 hover:text-slate-200 hover:underline">or paste new
                                            variables without revealing</button>
                                    </div>
                                </div>
                            @endif
                        </div>

                        <label class="flex items-start gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="replace" value="1" data-env-bulk-replace
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span>
                                Remove variables on {{ $scopeName }} that aren't in this list
                                <span class="block text-xs text-slate-500">
                                    {{ $isProject ? 'Leave this off to only add and update.' : 'Leave this off to only add and update. Removing an override brings back the inherited value.' }}
                                </span>
                            </span>
                        </label>

                        <div data-env-bulk-preview aria-live="polite" class="hidden space-y-3 rounded-lg border border-slate-200 bg-slate-50/60 p-4"></div>

                        <div class="flex flex-col gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                            <p class="flex items-center gap-1 text-xs text-slate-500">
                                <iconify-icon icon="lucide:lock" class="text-xs"></iconify-icon>
                                Values only load when you reveal them. {{ $saveHint }}
                            </p>
                            <div class="flex justify-end">
                                <x-button icon="lucide:check" data-env-bulk-save>Save variables</x-button>
                            </div>
                        </div>
                    </form>
                </div>
            </x-card>
        </div>

        <aside class="min-w-0 space-y-5">
            <x-card title="How inheritance works" subtitle="Later layers win when names match.">
                <ol class="space-y-0">
                    @foreach ($chain as $i => $step)
                        <li class="relative flex gap-3 pb-4 last:pb-0">
                            @if (!$loop->last)
                                <span class="absolute left-[11px] top-6 h-[calc(100%-1rem)] w-px bg-slate-200" aria-hidden="true"></span>
                            @endif
                            <span
                                class="relative z-10 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $step['here'] ? 'bg-purple-700 text-white' : 'bg-slate-100 text-slate-600' }}">{{ $i + 1 }}</span>
                            <div class="min-w-0 pt-0.5">
                                <p class="text-sm {{ $step['here'] ? 'font-semibold text-purple-800' : 'font-medium text-slate-800' }}">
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

            <x-card title="Using them in Drupal" subtitle="Read a value in web/sites/default/settings.php.">
                <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100" data-env-var-snippet><code>$settings['example'] =
  getenv('{{ $exampleKey }}');</code></pre>
            </x-card>
        </aside>
    </div>

    <div id="env-var-toast" class="fixed bottom-6 right-6 z-50 hidden rounded-lg bg-slate-900 px-4 py-2 text-sm text-white shadow-lg" role="status"
        aria-live="polite"></div>

    <script>
        (function() {
            const heading = document.getElementById('env-var-form-heading');
            const keyInput = document.getElementById('env-var-key');
            const valInput = document.getElementById('env-var-value');
            const cancel = document.getElementById('env-var-cancel');
            const toast = document.getElementById('env-var-toast');

            function flash(msg) {
                toast.textContent = msg;
                toast.classList.remove('hidden');
                setTimeout(() => toast.classList.add('hidden'), 2500);
            }

            async function fetchValue(url) {
                const resp = await fetch(url, {
                    headers: {
                        'Accept': 'application/json'
                    }
                });
                if (!resp.ok) throw new Error('reveal failed');
                return (await resp.json()).value;
            }

            function enterEditMode(key, mode) {
                showMode('single');
                heading.textContent = (mode === 'override' ? 'Override ' : 'Edit ') + key;
                keyInput.value = key;
                keyInput.readOnly = true;
                valInput.value = '';
                valInput.placeholder = 'New value (current is encrypted)';
                cancel.classList.remove('hidden');
                document.getElementById('env-var-form-card').scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
                valInput.focus({
                    preventScroll: true
                });
            }

            const panels = document.querySelectorAll('[data-env-mode-panel]');
            const tabs = document.querySelectorAll('[data-env-mode-tab]');

            function showMode(mode) {
                panels.forEach(p => p.classList.toggle('hidden', p.dataset.envModePanel !== mode));
                tabs.forEach(t => t.setAttribute('aria-selected', t.dataset.envModeTab === mode ? 'true' : 'false'));
                heading.textContent = mode === 'bulk' ? 'Paste variables' : heading.dataset.singleHeading;
            }

            tabs.forEach(tab => tab.addEventListener('click', (event) => {
                event.preventDefault();
                showMode(tab.dataset.envModeTab);
                if (tab.dataset.envModeTab === 'bulk') bulkText.focus();
            }));

            const bulkForm = document.getElementById('env-bulk-form');
            const bulkText = bulkForm.querySelector('[data-env-bulk-text]');
            const gutter = bulkForm.querySelector('[data-env-bulk-gutter]');
            const replace = bulkForm.querySelector('[data-env-bulk-replace]');
            const preview = bulkForm.querySelector('[data-env-bulk-preview]');
            const save = bulkForm.querySelector('[data-env-bulk-save]');
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            let errorLines = new Set();
            let previewTimer = null;
            let previewSeq = 0;

            const esc = (str) => String(str).replace(/[&<>"']/g, c => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            })[c]);

            function renderGutter() {
                const lines = Math.max(8, bulkText.value.split('\n').length);
                let html = '';
                for (let n = 1; n <= lines; n++) {
                    html += errorLines.has(n) ? `<div class="-mx-3 bg-red-500/20 px-3 text-red-300">${n}</div>` : `<div>${n}</div>`;
                }
                gutter.innerHTML = html;
                gutter.scrollTop = bulkText.scrollTop;
            }

            function setSave(count, enabled) {
                save.disabled = !enabled;
                save.lastChild.textContent = count > 0 ? ` Save ${count} ${count === 1 ? 'change' : 'changes'}` : ' Save variables';
            }

            const groups = [
                ['added', 'Added', 'lucide:plus', 'text-emerald-700', 'bg-emerald-100'],
                ['changed', 'Changed', 'lucide:pencil', 'text-amber-700', 'bg-amber-100'],
                ['removed', 'Removed', 'lucide:minus', 'text-red-700', 'bg-red-100'],
            ];

            function renderPreview(plan) {
                errorLines = new Set(plan.errors.map(e => e.line));
                renderGutter();
                let html = '';
                if (plan.errors.length) {
                    const items = plan.errors.map(e => '<li><span class="font-mono text-xs">Line ' + e.line + '</span> ' + esc(e.message) + '</li>').join('');
                    const title = plan.errors.length === 1 ? 'this line' : 'these lines';
                    html += '<div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800" data-env-bulk-errors>' +
                        '<p class="font-semibold text-red-950">Fix ' + title + ' before saving</p><ul class="mt-1 space-y-0.5">' + items + '</ul></div>';
                }
                if (plan.warnings.length) {
                    const items = plan.warnings.map(w => '<li class="flex items-center gap-1"><iconify-icon icon="lucide:alert-triangle"></iconify-icon>' +
                        '<span class="font-mono">Line ' + w.line + '</span> ' + esc(w.message) + '</li>').join('');
                    html += '<ul class="space-y-0.5 text-xs text-amber-800">' + items + '</ul>';
                }
                groups.forEach(([bucket, label, icon, text, bg]) => {
                    if (!plan[bucket].length) return;
                    const keyClass = bucket === 'removed' ? 'text-slate-500 line-through' : 'text-slate-900';
                    const rows = plan[bucket].map(r => '<li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm">' +
                        '<code class="font-mono font-medium ' + keyClass + '">' + esc(r.key) + '</code>' +
                        '<span class="font-mono text-xs text-slate-500">' + esc(r.masked) + '</span>' +
                        (r.note ? '<span class="rounded-full bg-purple-50 px-2 py-0.5 text-xs font-medium text-purple-700">' + esc(r.note) +
                            '</span>' : '') +
                        '</li>').join('');
                    html += '<div data-env-bulk-group="' + bucket + '">' +
                        '<p class="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide ' + text + '">' +
                        '<span class="flex h-4 w-4 items-center justify-center rounded ' + bg + '"><iconify-icon icon="' + icon +
                        '" class="text-[10px]"></iconify-icon></span>' +
                        label + ' · ' + plan[bucket].length + '</p>' +
                        '<ul class="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">' + rows + '</ul></div>';
                });
                if (plan.unchanged.length) {
                    html += '<p class="text-xs text-slate-500" data-env-bulk-unchanged>' + plan.unchanged.length + ' already set to the same value: ' + plan
                        .unchanged.map(r => esc(r.key)).join(', ') + '</p>';
                }
                if (!plan.errors.length && plan.change_count === 0) {
                    html += '<p class="text-sm text-slate-600">Nothing to change yet.</p>';
                }
                preview.innerHTML = html;
                preview.classList.remove('hidden');
                setSave(plan.change_count, plan.errors.length === 0 && plan.change_count > 0);
            }

            async function runPreview() {
                const seq = ++previewSeq;
                if (bulkText.value.trim() === '' && !replace.checked) {
                    errorLines = new Set();
                    renderGutter();
                    preview.classList.add('hidden');
                    setSave(0, false);
                    return;
                }
                try {
                    const resp = await fetch(bulkForm.dataset.previewUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify({
                            env_text: bulkText.value,
                            replace: replace.checked
                        }),
                    });
                    if (!resp.ok) throw new Error('preview failed (' + resp.status + ')');
                    const plan = await resp.json();
                    if (seq === previewSeq) renderPreview(plan);
                } catch (e) {
                    if (seq === previewSeq) flash('Could not check the variables: ' + e.message);
                }
            }

            function schedulePreview() {
                renderGutter();
                clearTimeout(previewTimer);
                previewTimer = setTimeout(runPreview, 350);
            }

            bulkText.addEventListener('input', schedulePreview);
            bulkText.addEventListener('scroll', () => gutter.scrollTop = bulkText.scrollTop);
            replace.addEventListener('change', schedulePreview);
            bulkForm.addEventListener('submit', (event) => {
                if (save.disabled) event.preventDefault();
            });
            setSave(0, false);
            renderGutter();

            const locked = bulkForm.querySelector('[data-env-bulk-locked]');
            if (locked) {
                locked.querySelector('[data-env-bulk-skip]').addEventListener('click', () => {
                    locked.remove();
                    bulkText.focus();
                });
                const reveal = locked.querySelector('[data-env-bulk-reveal]');
                reveal.addEventListener('click', async () => {
                    reveal.disabled = true;
                    try {
                        const resp = await fetch(reveal.dataset.url, {
                            headers: {
                                'Accept': 'application/json'
                            }
                        });
                        if (!resp.ok) throw new Error('reveal failed (' + resp.status + ')');
                        bulkText.value = (await resp.json()).text + '\n';
                        // The editor now holds the whole set, so deleting a line should delete the variable.
                        replace.checked = true;
                        locked.remove();
                        schedulePreview();
                        bulkText.focus();
                    } catch (e) {
                        reveal.disabled = false;
                        flash('Reveal failed: ' + e.message);
                    }
                });
            }

            cancel.addEventListener('click', (event) => {
                event.preventDefault();
                heading.textContent = 'Add a variable';
                keyInput.value = '';
                keyInput.readOnly = false;
                valInput.value = '';
                valInput.placeholder = 'sk_test_...';
                cancel.classList.add('hidden');
            });

            document.querySelectorAll('[data-envvar-action="edit"]').forEach(btn => {
                btn.addEventListener('click', (event) => {
                    event.preventDefault();
                    enterEditMode(btn.dataset.key, btn.dataset.mode);
                });
            });

            document.querySelectorAll('[data-envvar-action="copy"]').forEach(btn => {
                btn.addEventListener('click', async () => {
                    try {
                        await navigator.clipboard.writeText(await fetchValue(btn.dataset.url));
                        flash(btn.dataset.key + ' copied to clipboard');
                    } catch (e) {
                        flash('Copy failed: ' + e.message);
                    }
                });
            });

            document.querySelectorAll('[data-envvar-action="reveal"]').forEach(btn => {
                const valEl = btn.closest('[data-env-var-row]').querySelector('[data-envvar-value]');
                const masked = valEl.textContent;
                let revealed = false;
                btn.addEventListener('click', async () => {
                    if (revealed) {
                        valEl.textContent = masked;
                        btn.querySelector('iconify-icon').setAttribute('icon', 'lucide:eye');
                        revealed = false;
                        return;
                    }
                    try {
                        valEl.textContent = await fetchValue(btn.dataset.url);
                        btn.querySelector('iconify-icon').setAttribute('icon', 'lucide:eye-off');
                        revealed = true;
                    } catch (e) {
                        flash('Reveal failed: ' + e.message);
                    }
                });
            });
        })();
    </script>
    @unless ($isProject)
        @include('environments.partials.settings-close')
    @endunless
</x-app-layout>
