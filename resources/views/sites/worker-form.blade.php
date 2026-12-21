@php
    $editing = $worker !== null;
    $isEveryQueue = $editing && trim((string) $worker->command) === \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND;
    $kind = old('type', $editing ? ($worker->type === 'queue' || $isEveryQueue ? 'queue' : 'custom') : 'queue');
    $scope = old('queue_scope', $editing && $worker->type === 'queue' ? 'some' : 'all');
    $title = $editing ? 'Edit ' . $worker->name : 'Add worker';
    $action = $editing
        ? route('environments.workers.update', [$site->slug, $env->slug, $worker->id])
        : route('environments.workers.store', [$site->slug, $env->slug]);
    $backUrl = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $advancedOpen = $errors->hasAny(['time_limit', 'sleep', 'processes']);
@endphp
<x-app-layout :title="$title . ' · ' . $site->name" :currentSite="$site">
    <x-page-header :title="$title" :subtitle="'A process that keeps running beside ' . $env->label() . ', restarted if it stops.'" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Workers and jobs', 'url' => $backUrl],
        ['label' => $editing ? 'Edit worker' : 'Add worker'],
    ]" />

    <form method="POST" action="{{ $action }}" class="max-w-3xl space-y-6" data-worker-page>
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
            <legend class="mb-2 text-sm font-medium text-fg">What should it run?</legend>
            @foreach (['queue' => ['Drupal queue worker', 'Works through Drupal queues as items arrive, instead of waiting for cron.'], 'custom' => ['Custom background process', 'Keeps any long-running command going, such as a search indexer.']] as $value => [$label, $hint])
                <label
                    class="flex cursor-pointer gap-3 rounded-card border border-line bg-surface p-4 hover:border-line-control has-[:checked]:border-accent has-[:checked]:bg-accent-soft/40 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-accent">
                    <input type="radio" name="type" value="{{ $value }}" @checked($kind === $value) data-worker-kind
                        class="mt-1 h-4 w-4 border-line-control text-accent focus:ring-0 focus:ring-offset-0">
                    <span><span class="block font-medium text-fg">{{ $label }}</span><span
                            class="block text-sm text-fg-muted">{{ $hint }}</span></span>
                </label>
            @endforeach
        </fieldset>

        <div role="group" aria-label="Queues" class="space-y-3 rounded-card border border-line bg-surface p-4" data-worker-when="queue"
            @if ($kind !== 'queue') hidden @endif>
            <x-lifna::radio name="queue_scope" value="all" label="Every Drupal queue"
                description="Runs each queue in turn, including ones modules add later." :checked="$scope === 'all'" data-queue-scope />
            <x-lifna::radio name="queue_scope" value="some" label="Only these queues" description="For a busy queue that needs its own worker."
                :checked="$scope === 'some'" data-queue-scope />
            <div class="pl-6" data-queue-names @if ($scope !== 'some') hidden @endif>
                <x-lifna::label for="queues">Queue names</x-lifna::label>
                <x-lifna::input id="queues" name="queues" :value="old('queues', $editing ? implode(', ', $worker->queues ?? []) : '')" placeholder="commerce_order_emails"
                    hint="Separate several with commas. drush queue:list shows the names." :error="$errors->first('queues')" />
            </div>
        </div>

        <div data-worker-when="custom" @if ($kind !== 'custom') hidden @endif>
            <x-lifna::label for="command">Command</x-lifna::label>
            <x-lifna::input id="command" name="command" class="font-mono" :value="old('command', $editing && !$isEveryQueue ? $worker->command : '')" placeholder="drush search-api:index --batch-size=50"
                hint="Runs in {{ $env->label() }}'s container from the project root, and starts again after it exits." :error="$errors->first('command')" />
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-lifna::label for="name">Name</x-lifna::label>
                <x-lifna::input id="name" name="name" maxlength="60" required :value="old('name', $worker?->name ?? 'Drupal queues')" :error="$errors->first('name')" />
            </div>
            <div>
                <x-lifna::label for="worker-env">Environment</x-lifna::label>
                <p id="worker-env" class="flex min-h-9 items-center gap-2 text-sm text-fg">{{ $env->label() }}
                    @unless ($editing)
                        <x-lifna::link :href="route('sites.settings', [$site->slug, 'tab' => 'workers'])" class="text-xs">Change</x-lifna::link>
                    @endunless
                </p>
            </div>
        </div>

        <details class="rounded-card border border-line bg-surface" @if ($advancedOpen) open @endif>
            <summary class="flex min-h-11 cursor-pointer items-center gap-2 px-4 text-sm font-medium text-fg">Advanced: time limit, restart delay and processes
            </summary>
            <div class="grid gap-4 border-t border-line p-4 sm:grid-cols-3">
                <div>
                    <x-lifna::label for="time_limit">Time limit per run (seconds)</x-lifna::label>
                    <x-lifna::input id="time_limit" name="time_limit" type="number" min="0" max="3600" :value="old('time_limit', $worker?->time_limit ?? 60)" hint="0 means no limit."
                        :error="$errors->first('time_limit')" />
                </div>
                <div>
                    <x-lifna::label for="sleep">Restart delay (seconds)</x-lifna::label>
                    <x-lifna::input id="sleep" name="sleep" type="number" min="0" max="3600" :value="old('sleep', $worker?->sleep ?? 30)" hint="Wait after it stops."
                        :error="$errors->first('sleep')" />
                </div>
                <div>
                    <x-lifna::label for="processes">Processes</x-lifna::label>
                    <x-lifna::input id="processes" name="processes" type="number" min="1" :max="$processRoom" :value="old('processes', $worker?->processes ?? 1)"
                        hint="Up to {{ $processRoom }} on {{ $env->label() }}." :error="$errors->first('processes')" />
                </div>
            </div>
        </details>

        <input type="hidden" name="enabled" value="{{ old('enabled', $worker?->enabled ?? true) ? 1 : 0 }}">

        <div class="flex flex-wrap justify-end gap-2">
            <x-lifna::button variant="secondary" :href="$backUrl">Cancel</x-lifna::button>
            <x-lifna::button type="submit" :icon="$editing ? 'lucide:check' : 'lucide:plus'">{{ $editing ? 'Save worker' : 'Add worker' }}</x-lifna::button>
        </div>
    </form>

    <script>
        (() => {
            const form = document.querySelector('[data-worker-page]');
            const sync = () => {
                const kind = form.querySelector('[data-worker-kind]:checked')?.value;
                form.querySelectorAll('[data-worker-when]').forEach(el => {
                    el.hidden = el.dataset.workerWhen !== kind;
                });
                const some = form.querySelector('[data-queue-scope][value="some"]')?.checked;
                form.querySelector('[data-queue-names]').hidden = !some;
                const name = form.querySelector('#name');
                if (!name.dataset.touched) name.value = kind === 'queue' ? 'Drupal queues' : (name.value === 'Drupal queues' ? '' : name.value);
            };
            if (@json($editing)) form.querySelector('#name').dataset.touched = '1';
            form.querySelector('#name').addEventListener('input', event => {
                event.target.dataset.touched = '1';
            });
            form.querySelectorAll('[data-worker-kind], [data-queue-scope]').forEach(el => el.addEventListener('change', sync));
        })();
    </script>
</x-app-layout>
