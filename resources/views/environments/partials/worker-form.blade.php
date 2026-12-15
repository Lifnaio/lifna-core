@php
    $formId = $worker ? 'worker-' . $worker->id : 'new';
    $useOld = old('form_id') === $formId;
    $value = fn(string $key, mixed $fallback) => $useOld ? old($key, $fallback) : $fallback;
    $type = $value('type', $worker?->type ?? 'queue');
    $types = [
        'queue' => ['label' => 'Queue worker', 'icon' => 'lucide:list-checks', 'hint' => 'Works through Drupal queues with drush queue:run'],
        'schedule' => ['label' => 'Scheduled job', 'icon' => 'lucide:calendar-clock', 'hint' => 'Runs a command on a cron schedule'],
        'custom' => ['label' => 'Custom process', 'icon' => 'lucide:terminal', 'hint' => 'Keeps any long-running command going'],
    ];
    $field =
        'block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700 disabled:bg-slate-50 disabled:text-slate-500';
    $errorsFor = fn(string $key) => $useOld ? $errors->get($key) : [];
@endphp
<form method="POST" data-worker-form
    action="{{ $worker ? route('environments.workers.update', [$site->slug, $env->slug, $worker->id]) : route('environments.workers.store', [$site->slug, $env->slug]) }}"
    class="space-y-5">
    @csrf
    @if ($worker)
        @method('PUT')
    @endif
    <input type="hidden" name="form_id" value="{{ $formId }}">

    <fieldset>
        <legend class="mb-2 block text-sm font-medium text-slate-700">Type</legend>
        <div class="grid gap-2 sm:grid-cols-3">
            @foreach ($types as $key => $option)
                <label
                    class="relative flex cursor-pointer items-start gap-3 rounded-lg border border-slate-200 p-3 text-sm transition-colors hover:border-purple-200 has-[:checked]:border-purple-600 has-[:checked]:bg-purple-50/60 has-[:checked]:ring-1 has-[:checked]:ring-purple-600">
                    <input type="radio" name="type" value="{{ $key }}" @checked($type === $key) @disabled(!$canEdit) data-worker-type
                        class="sr-only">
                    <iconify-icon icon="{{ $option['icon'] }}" class="mt-0.5 text-lg text-purple-700"></iconify-icon>
                    <span>
                        <span class="block font-semibold text-slate-900">{{ $option['label'] }}</span>
                        <span class="block text-xs text-slate-500">{{ $option['hint'] }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        <x-field-error :messages="$errorsFor('type')" class="mt-2" />
    </fieldset>

    <div class="grid gap-4 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <x-label for="{{ $formId }}-name">Name</x-label>
            <input id="{{ $formId }}-name" name="name" type="text" maxlength="60" required @disabled(!$canEdit)
                value="{{ $value('name', $worker?->name ?? '') }}" placeholder="e.g. Search indexing" class="{{ $field }}">
            <x-field-error :messages="$errorsFor('name')" class="mt-1" />
        </div>

        <div class="sm:col-span-2" data-worker-field="queue">
            <x-label for="{{ $formId }}-queues">Queues</x-label>
            <input id="{{ $formId }}-queues" name="queues" type="text" @disabled(!$canEdit) data-worker-input="queues"
                value="{{ $value('queues', implode(', ', $worker?->queues ?? [])) }}" placeholder="search_api_index_task, mail_queue"
                class="{{ $field }} font-mono">
            <p class="mt-1 text-xs text-slate-500">Drupal queue names, separated by commas. Each one is worked through in turn. <code
                    class="rounded bg-slate-100 px-1 font-mono">drush queue:list</code> shows the queues your site has.</p>
            <x-field-error :messages="$errorsFor('queues')" class="mt-1" />
        </div>

        <div class="sm:col-span-2" data-worker-field="custom schedule">
            <x-label for="{{ $formId }}-command">Command</x-label>
            <input id="{{ $formId }}-command" name="command" type="text" maxlength="1000" @disabled(!$canEdit) data-worker-input="command"
                value="{{ $value('command', $worker?->command ?? '') }}" placeholder="drush search-api:index" spellcheck="false" autocomplete="off"
                class="{{ $field }} font-mono">
            @if ($canEdit)
                <div class="mt-2 flex flex-wrap gap-1.5" data-worker-field="schedule">
                    <span class="text-xs text-slate-500">Examples:</span>
                    <button type="button" data-worker-preset data-command="drush cron" data-schedule="*/15 * * * *"
                        class="rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 hover:border-purple-300 hover:text-purple-800">Drupal
                        cron
                        every 15 minutes</button>
                    <button type="button" data-worker-preset data-command="drush search-api:index" data-schedule="*/5 * * * *"
                        class="rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 hover:border-purple-300 hover:text-purple-800">Search API
                        indexing every 5 minutes</button>
                    <button type="button" data-worker-preset data-command="drush php:script scripts/nightly.php" data-schedule="0 3 * * *"
                        class="rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 hover:border-purple-300 hover:text-purple-800">A script
                        nightly at 3:00</button>
                </div>
                <div class="mt-2 flex flex-wrap gap-1.5" data-worker-field="custom">
                    <span class="text-xs text-slate-500">Examples:</span>
                    <button type="button" data-worker-preset data-command="drush search-api:index --batch-size=50"
                        class="rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 hover:border-purple-300 hover:text-purple-800">Search API
                        indexing</button>
                    <button type="button" data-worker-preset data-command="drush advancedqueue:queue:process default"
                        class="rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 hover:border-purple-300 hover:text-purple-800">Advanced
                        Queue</button>
                </div>
            @endif
            <x-field-error :messages="$errorsFor('command')" class="mt-1" />
        </div>

        <div data-worker-field="schedule">
            <x-label for="{{ $formId }}-schedule">Schedule</x-label>
            <input id="{{ $formId }}-schedule" name="schedule" type="text" maxlength="100" @disabled(!$canEdit) data-worker-input="schedule"
                value="{{ $value('schedule', $worker?->schedule ?? '*/15 * * * *') }}" spellcheck="false" autocomplete="off"
                class="{{ $field }} font-mono">
            <p class="mt-1 text-xs text-slate-500">Cron syntax in UTC: minute, hour, day of month, month, day of week.</p>
            <x-field-error :messages="$errorsFor('schedule')" class="mt-1" />
        </div>

        <div data-worker-field="queue">
            <x-label for="{{ $formId }}-time_limit">Time limit per run</x-label>
            <div class="relative">
                <input id="{{ $formId }}-time_limit" name="time_limit" type="number" min="0" max="3600" @disabled(!$canEdit)
                    data-worker-input="time_limit" value="{{ $value('time_limit', $worker?->time_limit ?? 60) }}" class="{{ $field }} pr-20">
                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-slate-400">seconds</span>
            </div>
            <p class="mt-1 text-xs text-slate-500">How long one run keeps claiming items. 0 runs until the queue is empty.</p>
            <x-field-error :messages="$errorsFor('time_limit')" class="mt-1" />
        </div>

        <div data-worker-field="queue custom">
            <x-label for="{{ $formId }}-sleep">Restart delay</x-label>
            <div class="relative">
                <input id="{{ $formId }}-sleep" name="sleep" type="number" min="0" max="3600" @disabled(!$canEdit)
                    data-worker-input="sleep" value="{{ $value('sleep', $worker?->sleep ?? 10) }}" class="{{ $field }} pr-20">
                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-slate-400">seconds</span>
            </div>
            <p class="mt-1 text-xs text-slate-500">The wait before the command runs again after it finishes or crashes.</p>
            <x-field-error :messages="$errorsFor('sleep')" class="mt-1" />
        </div>

        <div data-worker-field="queue custom">
            <x-label for="{{ $formId }}-processes">Processes</x-label>
            <input id="{{ $formId }}-processes" name="processes" type="number" min="1" max="{{ $processLimit }}"
                @disabled(!$canEdit) data-worker-input="processes" value="{{ $value('processes', $worker?->processes ?? 1) }}"
                class="{{ $field }}">
            <p class="mt-1 text-xs text-slate-500">Copies running side by side, each in its own container.</p>
            <x-field-error :messages="$errorsFor('processes')" class="mt-1" />
        </div>
    </div>

    <div>
        <p class="mb-1.5 text-sm font-medium text-slate-700">Command preview</p>
        <div class="overflow-x-auto rounded-xl bg-slate-900 px-4 py-3 font-mono text-sm leading-6 text-slate-100 ring-1 ring-slate-800">
            <code data-worker-preview class="whitespace-pre">{{ $worker?->isSchedule() ? $worker->schedule . '  ' : '' }}{{ $worker?->commandLine() }}</code>
        </div>
        <p data-worker-preview-caption class="mt-1.5 text-xs text-slate-500"></p>
    </div>

    @if ($canEdit)
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="hidden" name="enabled" value="0">
                <input type="checkbox" name="enabled" value="1" @checked($value('enabled', $worker?->enabled ?? true))
                    class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                Enabled
            </label>
            <x-button icon="{{ $worker ? 'lucide:save' : 'lucide:plus' }}">{{ $worker ? 'Save changes' : 'Add' }}</x-button>
        </div>
    @endif
</form>
