@php
    $editing = $job !== null;
    $presets = [
        'cron' => ['Drupal cron', 'drush cron', 'Cleanup, search indexing, feeds and anything modules do on cron.', '*/15 * * * *'],
        'search' => ['Search index', 'drush search-api:index', 'Indexes content that changed since the last run.', '*/30 * * * *'],
        'queue' => ['One queue', 'drush queue:run ', 'Empties one queue on a timetable. Add the queue name after the command.', '0 * * * *'],
        'own' => ['Your own command', '', 'Any command Drupal or your code provides.', '0 2 * * *'],
    ];
    $chosen = array_key_exists($preset, $presets) ? $preset : ($editing ? 'own' : 'cron');
    $schedule = old('schedule', $job?->schedule ?? $presets[$chosen][3]);
    $isPreset = array_key_exists($schedule, \App\Services\CronDescription::PRESETS);
    $title = $editing ? 'Edit ' . $job->name : 'Add scheduled job';
    $action = $editing
        ? route('environments.workers.update', [$site->slug, $env->slug, $job->id])
        : route('environments.workers.store', [$site->slug, $env->slug]);
    $backUrl = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $nextRuns = collect(array_keys(\App\Services\CronDescription::PRESETS))->mapWithKeys(
        fn($cron) => [$cron => \App\Services\CronDescription::nextRuns($cron)],
    );
    $current = \App\Services\CronDescription::nextRuns($isPreset ? $schedule : (old('schedule_custom', $schedule) ?: ''));
@endphp
<x-app-layout :title="$title . ' · ' . $site->name" :currentSite="$site">
    <x-page-header :title="$title" :subtitle="'A command that runs on ' . $env->label() . ' at set times.'" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Workers and jobs', 'url' => $backUrl],
        ['label' => $editing ? 'Edit scheduled job' : 'Add scheduled job'],
    ]" />

    <form method="POST" action="{{ $action }}" class="max-w-3xl space-y-6" data-job-page data-next-runs="{{ $nextRuns->toJson() }}">
        @csrf
        @if ($editing)
            @method('PUT')
        @endif
        <input type="hidden" name="type" value="schedule">

        @if ($errors->any())
            <x-lifna::alert tone="danger" title="Check the form" :live="false">
                <ul class="list-inside list-disc">
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </x-lifna::alert>
        @endif

        @unless ($editing)
            <fieldset>
                <legend class="mb-2 text-sm font-medium text-fg">Start from</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($presets as $key => [$label, $command, $hint, $cron])
                        <label
                            class="flex cursor-pointer gap-3 rounded-card border border-line bg-surface p-3 hover:border-line-control has-[:checked]:border-accent has-[:checked]:bg-accent-soft/40 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-accent">
                            <input type="radio" name="preset" value="{{ $key }}" @checked($chosen === $key) data-job-preset
                                data-name="{{ $key === 'own' ? '' : $label }}" data-command="{{ $command }}" data-schedule="{{ $cron }}"
                                class="mt-1 h-4 w-4 border-line-control text-accent focus:ring-0 focus:ring-offset-0">
                            <span class="min-w-0"><span class="block font-medium text-fg">{{ $label }}</span>
                                @if ($command !== '')
                                    <code class="block font-mono text-xs text-fg-muted">{{ trim($command) }}@if ($key === 'queue')
                                            &lt;name&gt;
                                        @endif
                                    </code>
                                @endif
                                <span class="block text-xs text-fg-muted">{{ $hint }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endunless

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-lifna::label for="name">Name</x-lifna::label>
                <x-lifna::input id="name" name="name" maxlength="60" required :value="old('name', $job?->name ?? ($chosen === 'own' ? '' : $presets[$chosen][0]))" :error="$errors->first('name')" />
            </div>
            <div>
                <x-lifna::label for="job-env">Environment</x-lifna::label>
                <p id="job-env" class="flex min-h-9 items-center gap-2 text-sm text-fg">{{ $env->label() }}
                    @unless ($editing)
                        <x-lifna::link :href="route('sites.settings', [$site->slug, 'tab' => 'workers'])" class="text-xs">Change</x-lifna::link>
                    @endunless
                </p>
            </div>
        </div>
        <div>
            <x-lifna::label for="command">Command</x-lifna::label>
            <x-lifna::input id="command" name="command" class="font-mono" required :value="old('command', $job?->command ?? $presets[$chosen][1])"
                hint="Runs in {{ $env->label() }}'s container from the project root." :error="$errors->first('command')" />
        </div>

        <div role="group" aria-labelledby="when-h" class="space-y-3 rounded-card border border-line bg-surface p-4">
            <p id="when-h" class="text-sm font-medium text-fg">When should it run?</p>
            <div class="sm:w-72">
                <x-lifna::label for="schedule">Every</x-lifna::label>
                <x-lifna::select id="schedule" name="schedule" data-job-schedule>
                    @foreach (\App\Services\CronDescription::PRESETS as $cron => $label)
                        <option value="{{ $cron }}" @selected($isPreset && $schedule === $cron)>{{ Str::after($label, 'Every ') }}</option>
                    @endforeach
                    <option value="custom" @selected(!$isPreset)>Something else (cron expression)</option>
                </x-lifna::select>
            </div>
            <p class="text-sm text-fg-muted" data-job-next role="status" aria-live="polite">
                @if ($current !== [])
                    Next runs: <span class="text-fg">{{ implode(', ', $current) }}</span> UTC.
                @else
                    Next runs show once the schedule is valid.
                @endif
            </p>
            <details @if (!$isPreset || $errors->has('schedule')) open @endif data-job-advanced>
                <summary class="flex min-h-9 cursor-pointer items-center text-sm font-medium text-fg">Advanced: cron syntax and time zone</summary>
                <div class="mt-2 space-y-2">
                    <x-lifna::label for="schedule_custom">Cron expression</x-lifna::label>
                    <x-lifna::input id="schedule_custom" name="schedule_custom" class="font-mono sm:w-72" :value="old('schedule_custom', $schedule)"
                        hint="Five fields: minute, hour, day of month, month, day of week. Times are UTC, so 0 2 * * * is 02:00 UTC." :error="$errors->first('schedule')"
                        data-job-custom />
                </div>
            </details>
        </div>

        @if ($lifnaCronCovers)
            <x-lifna::alert tone="info" title="Lifna stops its own cron run on {{ $env->label() }}" :live="false" data-job-cron-note
                @class([
                    'hidden' =>
                        !in_array($chosen, ['cron'], true) &&
                        !str_contains((string) $job?->command, 'cron'),
                ])>
                With your own job running drush cron, Lifna's every-15-minutes run stops while this job is on.
            </x-lifna::alert>
        @endif

        <input type="hidden" name="enabled" value="{{ old('enabled', $job?->enabled ?? true) ? 1 : 0 }}">

        <div class="flex flex-wrap justify-end gap-2">
            <x-lifna::button variant="secondary" :href="$backUrl">Cancel</x-lifna::button>
            <x-lifna::button type="submit" :icon="$editing ? 'lucide:check' : 'lucide:plus'">{{ $editing ? 'Save job' : 'Add scheduled job' }}</x-lifna::button>
        </div>
    </form>

    <script>
        (() => {
            const form = document.querySelector('[data-job-page]');
            const nextRuns = JSON.parse(form.dataset.nextRuns);
            const select = form.querySelector('[data-job-schedule]');
            const custom = form.querySelector('[data-job-custom]');
            const next = form.querySelector('[data-job-next]');
            const note = form.querySelector('[data-job-cron-note]');
            const name = form.querySelector('#name');
            const command = form.querySelector('#command');
            const showNext = () => {
                if (select.value === 'custom') {
                    next.textContent = 'Next runs show after you save a custom expression.';
                    form.querySelector('[data-job-advanced]').open = true;
                    return;
                }
                custom.value = select.value;
                next.innerHTML = '';
                next.append('Next runs: ');
                const strong = document.createElement('span');
                strong.className = 'text-fg';
                strong.textContent = (nextRuns[select.value] || []).join(', ');
                next.append(strong, ' UTC.');
            };
            select.addEventListener('change', showNext);
            custom.addEventListener('input', () => {
                const match = Object.keys(nextRuns).find(cron => cron === custom.value.trim());
                select.value = match ?? 'custom';
                if (match) showNext();
                else next.textContent = 'Next runs show after you save a custom expression.';
            });
            form.querySelectorAll('[data-job-preset]').forEach(radio => radio.addEventListener('change', () => {
                name.value = radio.dataset.name;
                command.value = radio.dataset.command;
                select.value = radio.dataset.schedule;
                showNext();
                note?.classList.toggle('hidden', radio.value !== 'cron');
                (radio.value === 'own' ? name : command).focus();
            }));
        })();
    </script>
</x-app-layout>
