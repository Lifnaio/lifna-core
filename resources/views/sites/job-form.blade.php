@php
    $editing = $job !== null;
    $presets = [
        'cron' => ['Drupal cron', 'drush cron', 'Cleanup, search indexing, feeds and anything modules do on cron.', '*/15 * * * *', 'lucide:refresh-cw'],
        'search' => ['Search index', 'drush search-api:index', 'Indexes content that changed since the last run.', '*/30 * * * *', 'lucide:search'],
        'queue' => [
            'One queue',
            'drush queue:run ',
            'Empties one queue on a timetable. Add the queue name after the command.',
            '0 * * * *',
            'lucide:list-checks',
        ],
        'own' => ['Your own command', '', 'Any command Drupal or your code provides.', '0 2 * * *', 'lucide:square-terminal'],
    ];
    $chosen = array_key_exists($preset, $presets) ? $preset : ($editing ? 'own' : 'cron');
    $schedule = old('schedule', $job?->schedule ?? $presets[$chosen][3]);
    $isPreset = array_key_exists($schedule, \App\Services\CronDescription::PRESETS);
    $timezone = old('timezone', $job?->scheduleTimezone() ?? 'UTC');
    $command = old('command', $job?->command ?? $presets[$chosen][1]);
    $title = $editing ? 'Edit ' . $job->name : 'Add scheduled job';
    $action = $editing
        ? route('environments.workers.update', [$site->slug, $env->slug, $job->id])
        : route('environments.workers.store', [$site->slug, $env->slug]);
    $listUrl = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $backUrl = $editing ? route('sites.workers.show', [$site->slug, $job->id]) : $listUrl;
    $expression = $isPreset ? $schedule : old('schedule_custom', $schedule);
    $current = \App\Services\CronDescription::nextRuns((string) $expression, 3, $timezone);
    $described = \App\Services\CronDescription::describe((string) $expression);
    $typed = new \App\Models\EnvironmentWorker(['command' => $command]);
    $showCronNote = $lifnaCronCovers && $typed->runsDrupalCron();
    $zones = array_values(array_diff(\DateTimeZone::listIdentifiers(), ['UTC']));
@endphp
<x-app-layout :title="$title . ' · ' . $site->name" :currentSite="$site">
    <x-page-header :title="$title" :subtitle="'A command that runs at set times.'" :breadcrumbs="array_values(
        array_filter([
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Workers and jobs', 'url' => $listUrl],
            $editing ? ['label' => $job->name, 'url' => $backUrl] : null,
            ['label' => $editing ? 'Edit' : 'Add scheduled job'],
        ]),
    )" />

    <form method="POST" action="{{ $action }}" class="max-w-3xl space-y-8" data-job-page
        data-next-runs-url="{{ route('sites.jobs.next-runs', $site->slug) }}">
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
                <legend class="mb-3 text-sm font-semibold text-fg">Start from</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($presets as $key => [$label, $presetCommand, $hint, $cron, $icon])
                        <x-lifna::choice-card name="preset" :value="$key" :icon="$icon" :label="$label" :description="$hint" :meta="$presetCommand === '' ? null : ($key === 'queue' ? 'drush queue:run <name>' : $presetCommand)"
                            :checked="$chosen === $key" data-job-preset data-name="{{ $key === 'own' ? '' : $label }}" data-command="{{ $presetCommand }}"
                            data-schedule="{{ $cron }}" />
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
                @if ($editing)
                    <p id="job-env" class="flex min-h-9 items-center text-sm text-fg">{{ $env->label() }}</p>
                @else
                    <x-lifna::select id="job-env" name="env" data-form-env>
                        @foreach ($choices as $choice)
                            <option value="{{ $choice['slug'] }}" data-choice="{{ json_encode($choice) }}" @selected($choice['slug'] === $env->slug)>{{ $choice['label'] }}
                            </option>
                        @endforeach
                    </x-lifna::select>
                @endif
            </div>
            <div class="sm:col-span-2">
                <x-lifna::label for="command">Command</x-lifna::label>
                <x-lifna::input id="command" name="command" class="font-mono" required :value="$command"
                    hint="Runs in the environment's container from the project root." :error="$errors->first('command')" />
            </div>
        </div>

        <fieldset>
            <legend class="mb-3 text-sm font-semibold text-fg">When should it run?</legend>
            <div class="space-y-4 rounded-card border border-line bg-surface p-4 shadow-surface sm:p-5">
                <div class="sm:w-80">
                    <x-lifna::label for="schedule">Every</x-lifna::label>
                    <x-lifna::select id="schedule" name="schedule" data-job-schedule>
                        @foreach (\App\Services\CronDescription::PRESETS as $cron => $label)
                            <option value="{{ $cron }}" @selected($isPreset && $schedule === $cron)>{{ Str::after($label, 'Every ') }}</option>
                        @endforeach
                        <option value="custom" @selected(!$isPreset)>Something else (cron expression)</option>
                    </x-lifna::select>
                </div>
                <div class="rounded-control bg-subtle/60 px-3 py-2.5 text-sm" data-job-next role="status" aria-live="polite">
                    @if ($current !== [])
                        <span class="text-fg" data-job-described>{{ $described }}</span><span class="text-fg-muted"> · next runs </span><span
                            class="text-fg" data-job-runs>{{ implode(', ', $current) }}</span> <span class="text-fg-muted"
                            data-job-zone>{{ $timezone }}</span>
                    @else
                        <span class="text-fg-muted">Next runs show once the cron expression is valid.</span>
                    @endif
                </div>
            </div>
        </fieldset>

        <x-lifna::disclosure title="Advanced" summary="Cron expression and time zone" :open="!$isPreset || $timezone !== 'UTC' || $errors->hasAny(['schedule', 'timezone'])" :level="2" data-job-advanced>
            <div class="grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
                <div>
                    <x-lifna::label for="schedule_custom">Cron expression</x-lifna::label>
                    <x-lifna::input id="schedule_custom" name="schedule_custom" class="font-mono" :value="$expression"
                        hint="Minute, hour, day of month, month, day of week." :error="$errors->first('schedule')" data-job-custom />
                </div>
                <div>
                    <x-lifna::label for="timezone">Time zone</x-lifna::label>
                    <x-lifna::select id="timezone" name="timezone" data-job-timezone>
                        <option value="UTC" @selected($timezone === 'UTC')>UTC (Lifna's default)</option>
                        @foreach ($zones as $zone)
                            <option value="{{ $zone }}" @selected($timezone === $zone)>{{ str_replace('_', ' ', $zone) }}</option>
                        @endforeach
                    </x-lifna::select>
                    @error('timezone')
                        <x-lifna::field-error>{{ $message }}</x-lifna::field-error>
                    @enderror
                    <p class="mt-1.5 text-xs text-fg-muted">Pick a city to follow its clock changes, so 03:00 stays 03:00 there in summer.</p>
                </div>
            </div>
        </x-lifna::disclosure>

        <div>
            <p class="mb-2 text-sm font-semibold text-fg" id="preview-h">What will run</p>
            <x-lifna::log-viewer :log="trim($command) !== '' ? trim($command) : 'Type a command to see what will run.'" source="{{ $env->label() }} · project root" :compact="true" maxHeight="max-h-40" data-job-preview />
        </div>

        @if ($lifnaCronCovers || !$editing)
            <x-lifna::alert tone="info" title="Lifna stops its own cron run" :live="false" data-job-cron-note @class(['hidden' => !$showCronNote])>
                With your own job running drush cron, Lifna's every-15-minutes run stops while this job is on.
            </x-lifna::alert>
        @endif

        @if ($editing)
            <div class="flex items-start justify-between gap-4 rounded-card border border-line bg-surface p-4 shadow-surface">
                <div>
                    <p class="text-sm font-medium text-fg" id="enabled-label">On schedule</p>
                    <p class="text-xs text-fg-muted">Turn off to pause the job without losing its settings or history.</p>
                </div>
                <input type="hidden" name="enabled" value="0">
                <x-lifna::toggle name="enabled" value="1" :checked="(bool) old('enabled', $job->enabled)" aria-labelledby="enabled-label" />
            </div>
        @else
            <input type="hidden" name="enabled" value="1">
        @endif

        <div class="flex flex-wrap justify-end gap-2 border-t border-line pt-6">
            <x-lifna::button variant="secondary" :href="$backUrl">Cancel</x-lifna::button>
            <x-lifna::button type="submit" :icon="$editing ? 'lucide:check' : 'lucide:plus'">{{ $editing ? 'Save job' : 'Add scheduled job' }}</x-lifna::button>
        </div>
    </form>

    <script>
        (() => {
            const form = document.querySelector('[data-job-page]');
            const select = form.querySelector('[data-job-schedule]');
            const custom = form.querySelector('[data-job-custom]');
            const zone = form.querySelector('[data-job-timezone]');
            const next = form.querySelector('[data-job-next]');
            const note = form.querySelector('[data-job-cron-note]');
            const name = form.querySelector('#name');
            const command = form.querySelector('#command');
            const preview = form.querySelector('[data-job-preview] [data-log-text]');
            const presets = @json(array_keys(\App\Services\CronDescription::PRESETS));
            let pending;
            let cronCovers = @json($lifnaCronCovers);
            const showNote = () => note?.classList.toggle('hidden', !cronCovers || !/drush\s+(core:)?cron(?![\w:-])/.test(command.value));
            const line = (...parts) => {
                next.replaceChildren(...parts.map(([text, cls]) => Object.assign(document.createElement('span'), {
                    textContent: text,
                    className: cls
                })));
            };
            const refresh = () => {
                clearTimeout(pending);
                pending = setTimeout(async () => {
                    const url = new URL(form.dataset.nextRunsUrl, window.location.origin);
                    url.searchParams.set('schedule', custom.value);
                    url.searchParams.set('timezone', zone.value);
                    try {
                        const data = await (await fetch(url, {
                            headers: {
                                Accept: 'application/json'
                            }
                        })).json();
                        if (!data.valid) return line(['Next runs show once the cron expression is valid.', 'text-fg-muted']);
                        line([data.description, 'text-fg'], [' · next runs ', 'text-fg-muted'], [data.runs.join(', '), 'text-fg'], [
                            ` ${data.timezone}`, 'text-fg-muted'
                        ]);
                    } catch {
                        line(['Next runs could not be worked out just now.', 'text-fg-muted']);
                    }
                }, 250);
            };
            select.addEventListener('change', () => {
                if (select.value === 'custom') {
                    form.querySelector('[data-job-advanced]').open = true;
                    custom.focus();
                } else custom.value = select.value;
                refresh();
            });
            custom.addEventListener('input', () => {
                const value = custom.value.trim().replace(/\s+/g, ' ');
                select.value = presets.includes(value) ? value : 'custom';
                refresh();
            });
            zone.addEventListener('change', refresh);
            command.addEventListener('input', () => {
                if (preview) preview.textContent = command.value.trim() || 'Type a command to see what will run.';
                showNote();
            });
            form.querySelector('[data-form-env]')?.addEventListener('change', event => {
                const choice = JSON.parse(event.target.selectedOptions[0].dataset.choice);
                form.action = choice.action;
                cronCovers = choice.cron;
                const source = form.querySelector('[data-job-preview] [data-log-source]');
                if (source) source.textContent = `${choice.label} · project root`;
                showNote();
            });
            form.querySelectorAll('input[name="preset"]').forEach(radio => radio.addEventListener('change', () => {
                const card = radio.closest('[data-job-preset]').dataset;
                name.value = card.name;
                command.value = card.command;
                command.dispatchEvent(new Event('input'));
                select.value = card.schedule;
                custom.value = card.schedule;
                refresh();
                (radio.value === 'own' ? name : command).focus();
            }));
        })();
    </script>
</x-app-layout>
