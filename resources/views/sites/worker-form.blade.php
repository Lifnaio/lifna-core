@php
    $editing = $worker !== null;
    $isEveryQueue = $editing && trim((string) $worker->command) === \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND;
    $kind = old('type', $editing ? ($worker->type === 'queue' || $isEveryQueue ? 'queue' : 'custom') : ($preset === 'custom' ? 'custom' : 'queue'));
    $scope = old('queue_scope', $editing && $worker->type === 'queue' ? 'some' : 'all');
    $title = $editing ? 'Edit ' . $worker->name : 'Add worker';
    $action = $editing
        ? route('environments.workers.update', [$site->slug, $env->slug, $worker->id])
        : route('environments.workers.store', [$site->slug, $env->slug]);
    $backUrl = $editing
        ? route('sites.workers.show', [$site->slug, $worker->id])
        : route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $advancedOpen = $errors->hasAny(['time_limit', 'sleep', 'processes']);
    $timeLimit = (int) old('time_limit', $worker?->time_limit ?? 60);
    $sleep = (int) old('sleep', $worker?->sleep ?? 30);
    $processes = (int) old('processes', $worker?->processes ?? 1);
    $queues = old('queues', $editing ? implode(', ', $worker->queues ?? []) : '');
    $command = old('command', $editing && !$isEveryQueue ? $worker->command : '');
    $preview = match (true) {
        $kind === 'custom' => $command !== '' ? $command : 'Type a command to see what will run.',
        $scope === 'some' && trim($queues) !== '' => collect(preg_split('/[\s,]+/', trim($queues)))
            ->filter()
            ->map(fn($q) => 'drush queue:run ' . $q . ($timeLimit > 0 ? ' --time-limit=' . $timeLimit : ''))
            ->join(' && '),
        $scope === 'some' => 'Name a queue to see what will run.',
        default => \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND,
    };
    $advancedSummary = fn() => ($kind === 'queue' && $scope === 'some' ? 'Time limit ' . ($timeLimit > 0 ? $timeLimit . ' s' : 'off') . ' · ' : '') .
        'restarts after ' .
        $sleep .
        ' s · ' .
        $processes .
        ' ' .
        ($processes === 1 ? 'process' : 'processes');
@endphp
<x-app-layout :title="$title . ' · ' . $site->name" :currentSite="$site">
    <x-page-header :title="$title" :subtitle="'A process that keeps running beside the site, restarted if it stops.'" :breadcrumbs="array_values(
        array_filter([
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Workers and jobs', 'url' => route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug])],
            $editing ? ['label' => $worker->name, 'url' => $backUrl] : null,
            ['label' => $editing ? 'Edit' : 'Add worker'],
        ]),
    )" />

    <form method="POST" action="{{ $action }}" class="max-w-3xl space-y-8" data-worker-page>
        @csrf
        @if ($editing)
            @method('PUT')
        @endif

        @if ($errors->any())
            <x-lifna::alert tone="danger" title="Check the form" :live="false">
                <ul class="list-inside list-disc">
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </x-lifna::alert>
        @endif

        <fieldset class="space-y-3">
            <legend class="mb-3 text-sm font-semibold text-fg">What should it run?</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-lifna::choice-card name="type" value="queue" icon="lucide:list-checks" label="Drupal queue worker"
                    description="Works through Drupal queues as items arrive, instead of waiting for cron." :checked="$kind === 'queue'" data-worker-kind />
                <x-lifna::choice-card name="type" value="custom" icon="lucide:square-terminal" label="Custom background process"
                    description="Keeps any long-running command going, such as a search indexer." :checked="$kind === 'custom'" data-worker-kind />
            </div>
        </fieldset>

        <fieldset class="space-y-3" data-worker-when="queue" @if ($kind !== 'queue') hidden @endif>
            <legend class="mb-3 text-sm font-semibold text-fg">Which queues?</legend>
            <div class="space-y-3 rounded-card border border-line bg-surface p-4 shadow-surface">
                <x-lifna::radio name="queue_scope" value="all" label="Every Drupal queue"
                    description="Runs each queue in turn, including ones modules add later." :checked="$scope === 'all'" data-queue-scope />
                <x-lifna::radio name="queue_scope" value="some" label="Only these queues" description="For a busy queue that needs its own worker."
                    :checked="$scope === 'some'" data-queue-scope />
                <div class="pl-6" data-queue-names @if ($scope !== 'some') hidden @endif>
                    <x-lifna::label for="queues">Queue names</x-lifna::label>
                    <x-lifna::input id="queues" name="queues" :value="$queues" placeholder="commerce_order_emails"
                        hint="Separate several with commas. drush queue:list shows the names." :error="$errors->first('queues')" data-preview-input />
                </div>
            </div>
        </fieldset>

        <div data-worker-when="custom" @if ($kind !== 'custom') hidden @endif>
            <x-lifna::label for="command">Command</x-lifna::label>
            <x-lifna::input id="command" name="command" class="font-mono" :value="$command" placeholder="drush search-api:index --batch-size=50"
                hint="Runs in the environment's container from the project root, and starts again after it exits." :error="$errors->first('command')" data-preview-input />
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-lifna::label for="name">Name</x-lifna::label>
                <x-lifna::input id="name" name="name" maxlength="60" required :value="old('name', $worker?->name ?? ($kind === 'queue' ? 'Drupal queues' : ''))" :error="$errors->first('name')" />
            </div>
            <div>
                <x-lifna::label for="worker-env">Environment</x-lifna::label>
                @if ($editing)
                    <p id="worker-env" class="flex min-h-9 items-center text-sm text-fg">{{ $env->label() }}</p>
                @else
                    <x-lifna::select id="worker-env" name="env" data-form-env>
                        @foreach ($choices as $choice)
                            <option value="{{ $choice['slug'] }}" data-choice="{{ json_encode($choice) }}" @selected($choice['slug'] === $env->slug)>{{ $choice['label'] }}
                            </option>
                        @endforeach
                    </x-lifna::select>
                @endif
            </div>
        </div>

        <x-lifna::disclosure title="Advanced" :summary="$advancedSummary()" :open="$advancedOpen" :level="2" data-worker-advanced>
            <div class="grid gap-4 p-4 sm:grid-cols-3 sm:p-5">
                <div data-time-limit @if (!($kind === 'queue' && $scope === 'some')) hidden @endif>
                    <x-lifna::label for="time_limit">Time limit per run</x-lifna::label>
                    <x-lifna::input id="time_limit" name="time_limit" type="number" min="0" max="3600" :value="$timeLimit"
                        hint="Seconds. 0 for no limit." :error="$errors->first('time_limit')" data-preview-input />
                </div>
                <div>
                    <x-lifna::label for="sleep">Restart delay</x-lifna::label>
                    <x-lifna::input id="sleep" name="sleep" type="number" min="0" max="3600" :value="$sleep"
                        hint="Seconds to wait before starting again." :error="$errors->first('sleep')" data-preview-input />
                </div>
                <div>
                    <x-lifna::label for="processes">Processes</x-lifna::label>
                    <x-lifna::input id="processes" name="processes" type="number" min="1" :max="$processRoom" :value="$processes"
                        hint="Up to {{ $processRoom }} here." :error="$errors->first('processes')" data-preview-input />
                </div>
            </div>
        </x-lifna::disclosure>

        <div>
            <p class="mb-2 text-sm font-semibold text-fg" id="preview-h">What will run</p>
            <x-lifna::log-viewer :log="$preview" source="{{ $env->label() }} · {{ $processes === 1 ? '1 process' : $processes . ' processes' }}"
                :compact="true" maxHeight="max-h-40" data-worker-preview />
            <p class="mt-2 text-xs text-fg-muted">It starts again whenever it exits, and after every deployment.</p>
        </div>

        @if ($editing)
            <div class="flex items-start justify-between gap-4 rounded-card border border-line bg-surface p-4 shadow-surface">
                <div>
                    <p class="text-sm font-medium text-fg" id="enabled-label">Running</p>
                    <p class="text-xs text-fg-muted">Turn off to pause the worker without losing its settings.</p>
                </div>
                <input type="hidden" name="enabled" value="0">
                <x-lifna::toggle name="enabled" value="1" :checked="(bool) old('enabled', $worker->enabled)" aria-labelledby="enabled-label" data-worker-enabled />
            </div>
        @else
            <input type="hidden" name="enabled" value="1">
        @endif

        <div class="flex flex-wrap justify-end gap-2 border-t border-line pt-6">
            <x-lifna::button variant="secondary" :href="$backUrl">Cancel</x-lifna::button>
            <x-lifna::button type="submit" :icon="$editing ? 'lucide:check' : 'lucide:plus'">{{ $editing ? 'Save worker' : 'Add worker' }}</x-lifna::button>
        </div>
    </form>

    <script>
        (() => {
            const form = document.querySelector('[data-worker-page]');
            const everyQueue = @json(\App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND);
            const preview = form.querySelector('[data-worker-preview] [data-log-text]');
            const source = form.querySelector('[data-worker-preview] [data-log-source]');
            const summary = form.querySelector('[data-worker-advanced] [data-lifna-disclosure-summary]');
            let envLabel = @json($env->label());
            const value = selector => form.querySelector(selector)?.value.trim() ?? '';
            const render = () => {
                const kind = form.querySelector('input[name="type"]:checked')?.value;
                const some = form.querySelector('input[name="queue_scope"][value="some"]')?.checked;
                const limit = parseInt(value('#time_limit'), 10) || 0;
                const processes = parseInt(value('#processes'), 10) || 1;
                const sleep = parseInt(value('#sleep'), 10) || 0;
                let text = everyQueue;
                if (kind === 'custom') text = value('#command') || 'Type a command to see what will run.';
                else if (some) {
                    const names = value('#queues').split(/[\s,]+/).filter(Boolean);
                    text = names.length ? names.map(q => `drush queue:run ${q}${limit > 0 ? ` --time-limit=${limit}` : ''}`).join(' && ') :
                        'Name a queue to see what will run.';
                }
                if (preview) preview.textContent = text;
                if (source) source.textContent = `${envLabel} · ${processes === 1 ? '1 process' : `${processes} processes`}`;
                form.querySelector('[data-time-limit]').hidden = !(kind === 'queue' && some);
                if (summary) summary.textContent =
                    `${kind === 'queue' && some ? `Time limit ${limit > 0 ? `${limit} s` : 'off'} · ` : ''}restarts after ${sleep} s · ${processes} ${processes === 1 ? 'process' : 'processes'}`;
            };
            const sync = () => {
                const kind = form.querySelector('input[name="type"]:checked')?.value;
                form.querySelectorAll('[data-worker-when]').forEach(el => {
                    el.hidden = el.dataset.workerWhen !== kind;
                });
                form.querySelector('[data-queue-names]').hidden = !form.querySelector('input[name="queue_scope"][value="some"]')?.checked;
                const name = form.querySelector('#name');
                if (!name.dataset.touched) name.value = kind === 'queue' ? 'Drupal queues' : (name.value === 'Drupal queues' ? '' : name.value);
                render();
            };
            form.querySelector('[data-form-env]')?.addEventListener('change', event => {
                const choice = JSON.parse(event.target.selectedOptions[0].dataset.choice);
                const processes = form.querySelector('#processes');
                form.action = choice.action;
                envLabel = choice.label;
                processes.max = choice.room;
                const hint = document.getElementById(processes.getAttribute('aria-describedby') ?? '');
                if (hint) hint.textContent = `Up to ${choice.room} here.`;
                render();
            });
            if (@json($editing)) form.querySelector('#name').dataset.touched = '1';
            form.querySelector('#name').addEventListener('input', event => {
                event.target.dataset.touched = '1';
            });
            form.querySelectorAll('input[name="type"], input[name="queue_scope"]').forEach(el => el.addEventListener('change', sync));
            form.querySelectorAll('[data-preview-input]').forEach(el => el.addEventListener('input', render));
        })();
    </script>
</x-app-layout>
