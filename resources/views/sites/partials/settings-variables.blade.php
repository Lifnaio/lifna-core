@php
    $env = $settingsEnv;
    $settingsSnippet = "\$settings['example'] = getenv('{$variables['exampleKey']}');";
    $scopeName = $env?->label() ?? 'Site-wide';
    $staged = $env?->envVarsAreStaged() ?? false;
    $saveLabel = match (true) {
        $env === null => 'Save',
        $staged => 'Save for next release',
        default => 'Save and restart ' . $env->label(),
    };
    $pendingKeys = $variables['pending'] ? array_merge($variables['pending']['added'], $variables['pending']['changed'], $variables['pending']['removed']) : [];
    $pendingCount = count($pendingKeys);
    $inheritedCount = count($variables['inherited']);
    $mask = \App\Services\EnvVariableBulkEditor::MASK;
@endphp
<x-partials.environment-picker :edits="true" :environments="$settingsEnvironments" :env="$env" :keep="['tab' => 'variables']" :siteWide="true" label="Variables for"
    :note="$staged ? 'Releases are manual, so saved changes wait for the next one.' : null" />

@if ($env && $pendingCount > 0)
    <x-lifna::alert tone="warning" :title="$pendingCount . ' ' . Str::plural('change', $pendingCount) . ' waiting for the next release'" :live="false" class="mb-5" data-env-pending>
        {{ implode(', ', $pendingKeys) }}. {{ $env->label() }} keeps its current values until you apply them or release.
        <x-slot:actions>
            <form method="POST" action="{{ route('environments.apply-pending-env-vars', [$site->slug, $env->slug]) }}">
                @csrf
                <x-lifna::button size="sm" type="submit" icon="lucide:rotate-cw">Apply now and restart</x-lifna::button>
            </form>
            <x-lifna::button size="sm" variant="secondary" type="button" onclick="openConfirmModal('discard-pending-vars')">Discard
                changes…</x-lifna::button>
        </x-slot:actions>
    </x-lifna::alert>
    <x-lifna::confirm-modal id="discard-pending-vars" title="Discard the waiting changes?" :message="'Saved changes to ' . implode(', ', $pendingKeys) . ' are dropped. ' . $env->label() . ' keeps the values it has now.'" confirmLabel="Discard changes" confirmTone="danger"
        :action="route('environments.discard-pending-env-vars', [$site->slug, $env->slug])" />
@endif

<div class="space-y-5">
    <form method="POST" action="{{ $variables['bulkUrl'] }}" id="env-vars-form" data-env-form data-preview-url="{{ $variables['previewUrl'] }}"
        data-export-url="{{ $variables['exportUrl'] }}" data-inherited-from="{{ json_encode($variables['inheritedFrom']) }}"
        data-overridden-in="{{ json_encode($variables['overriddenIn']) }}" data-scope-name="{{ $scopeName }}" class="min-w-0 space-y-5">
        @csrf
        <input type="hidden" name="replace" value="1">

        <x-lifna::card padding="p-0" data-env-card>
            <div class="space-y-3 p-5">
                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <div class="min-w-0">
                        <h2 id="env-vars-label" class="flex min-h-8 items-center gap-2 text-sm font-semibold text-fg">
                            {{ $env ? $env->label() . "'s own variables" : 'Site-wide variables' }}
                            <x-lifna::badge>{{ $variables['count'] > 0 ? $variables['count'] . ' set' : 'None set' }}</x-lifna::badge>
                        </h2>
                    </div>
                    <div class="flex gap-2">
                        @if ($variables['count'] > 0)
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:eye" type="button" data-env-reveal>Reveal values</x-lifna::button>
                        @endif
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:download" type="button" data-env-download>Download .env</x-lifna::button>
                    </div>
                </div>

                @if ($errors->bulk->any())
                    <x-lifna::alert tone="danger" title="Nothing was saved" :live="false" data-env-server-errors>
                        <ul class="list-inside list-disc space-y-0.5">
                            @foreach ($errors->bulk->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </x-lifna::alert>
                @endif

                @unless ($env)
                    <p class="text-sm text-fg-muted">Previews built from pull requests get these too, so keep Production's own passwords and keys under Production.
                        Environments pick up changes on their next restart.</p>
                @endunless

                <div class="relative overflow-hidden rounded-card bg-terminal font-mono text-sm leading-6 ring-1 ring-terminal-line focus-within:ring-2 focus-within:ring-accent"
                    data-env-editor>
                    <div class="pointer-events-none absolute inset-y-0 left-0 w-12 bg-terminal-header" aria-hidden="true"></div>
                    <div class="relative min-h-[12rem] py-3">
                        <div data-env-rows aria-hidden="true" class="text-terminal-fg"></div>
                        <textarea id="env-vars-text" name="env_text" aria-labelledby="env-vars-label" aria-describedby="env-vars-hint" spellcheck="false" autocapitalize="off"
                            autocomplete="off" data-env-text placeholder="# Paste a .env file or type KEY=value lines"
                            class="absolute inset-y-0 left-12 right-0 block resize-none overflow-hidden whitespace-pre-wrap break-words border-0 bg-transparent px-4 py-3 font-mono text-sm leading-6 text-transparent caret-terminal-fg selection:bg-accent-solid/40 placeholder:text-terminal-muted focus:outline-none focus:ring-0">{{ $variables['text'] }}</textarea>
                    </div>
                </div>
                <div data-env-errors aria-live="polite" class="hidden rounded-lg border border-danger-line bg-danger-soft p-3 text-sm text-danger-fg"></div>
                <p id="env-vars-hint" class="text-xs text-fg-muted">
                    @if ($variables['count'] > 0)
                        Values stay hidden until you reveal them, and a line left as {{ $mask }} keeps its value. Delete a line to remove that
                        variable.
                    @else
                        One KEY=value per line. Values are stored encrypted and hidden once saved.
                    @endif
                </p>
            </div>

            @if ($variables['overrides'] !== [])
                <div class="border-t border-line px-5 py-4" data-env-overrides>
                    <h3 class="text-sm font-semibold text-fg">Overrides</h3>
                    <p class="mt-0.5 text-xs text-fg-muted">{{ $env->label() }} uses its own value for these. Going back to the shared value removes the line
                        above, and applies when you save.</p>
                    <ul class="mt-2 divide-y divide-line">
                        @foreach ($variables['overrides'] as $key => $from)
                            <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
                                <span class="min-w-0 break-all font-mono text-xs text-fg">{{ $key }}</span>
                                <x-lifna::button size="sm" variant="ghost" type="button"
                                    data-env-restore="{{ $key }}">{{ $from === 'project' ? 'Use the site-wide value' : 'Use ' . $from . '’s value' }}<span
                                        class="sr-only"> for {{ $key }}</span></x-lifna::button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($inheritedCount > 0)
                <x-lifna::disclosure :framed="false" :level="3" :open="$inheritedCount <= 5" title="Inherited variables"
                    :summary="$inheritedCount.
                    ' set elsewhere'" class="border-t border-line" data-env-inherited-section>
                    <ul class="divide-y divide-line px-5" data-env-inherited>
                        @foreach ($variables['inherited'] as $row)
                            <li class="flex items-center justify-between gap-3 py-2">
                                <span class="min-w-0 sm:flex sm:flex-1 sm:items-baseline sm:gap-4"><span
                                        class="block break-all font-mono text-xs text-fg sm:w-1/2">{{ $row['key'] }}</span><span
                                        class="block text-xs text-fg-muted">{{ $row['note'] === 'From project' ? 'From site-wide' : $row['note'] }}</span></span>
                                <x-lifna::button size="sm" variant="ghost" type="button" data-env-override="{{ $row['key'] }}"
                                    aria-label="Override {{ $row['key'] }}">Override</x-lifna::button>
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::disclosure>
            @endif

            @if ($env)
                <fieldset class="border-t border-line px-5 py-4" data-env-sharing>
                    <legend class="sr-only">Who else gets {{ $env->label() }}'s variables</legend>
                    <p class="text-sm font-semibold text-fg" aria-hidden="true">Who else gets these</p>
                    <div class="mt-2 grid gap-x-8 gap-y-2 sm:grid-cols-2">
                        <div>
                            <input type="hidden" name="env_vars_inheritable" value="0">
                            <x-lifna::checkbox id="env-vars-inheritable" name="env_vars_inheritable" value="1" :checked="(bool) $env->env_vars_inheritable" data-env-sharing-toggle
                                label="Environments copied from {{ $env->label() }}" description="They use these unless they set their own." />
                        </div>
                        <div>
                            <input type="hidden" name="share_env_vars_with_previews" value="0">
                            <x-lifna::checkbox id="env-vars-previews" name="share_env_vars_with_previews" value="1" :checked="(bool) $env->share_env_vars_with_previews"
                                data-env-sharing-toggle label="Previews of pull requests"
                                description="Leave off to keep {{ $env->label() }}'s secrets out of pull request code." />
                        </div>
                    </div>
                </fieldset>
            @endif

            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-line bg-subtle/60 px-5 py-3">
                <span class="mr-auto text-sm text-fg-muted" data-env-status role="status" aria-live="polite">No unsaved changes</span>
                <x-lifna::button variant="ghost" type="button" data-env-reset hidden>Undo edits</x-lifna::button>
                <x-lifna::button icon="lucide:list-checks" type="button" data-env-review disabled>Review changes</x-lifna::button>
            </div>
        </x-lifna::card>

        <x-lifna::card padding="p-0" class="hidden" data-env-review-panel tabindex="-1" aria-labelledby="env-review-h">
            <div class="border-b border-line px-5 py-3">
                <h3 id="env-review-h" class="text-sm font-semibold text-fg">Review changes</h3>
                <p class="text-xs text-fg-muted">Nothing is saved until you confirm.
                    @if ($staged)
                        Releases to {{ $env->label() }} are manual, so the change waits for the next one.
                    @endif
                </p>
            </div>
            <ul class="divide-y divide-line text-sm" data-env-review-list></ul>
            <div class="space-y-3 px-5 py-3">
                <label class="hidden items-start gap-2.5 text-sm text-fg" data-env-confirm-row>
                    <input type="checkbox" name="confirm_removals" value="1" data-env-confirm
                        class="mt-0.5 h-4 w-4 rounded-[4px] border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25">
                    <span data-env-confirm-text>Yes, remove these variables</span>
                </label>
                <div class="flex flex-wrap justify-end gap-2">
                    <x-lifna::button variant="secondary" type="button" data-env-back>Back to editing</x-lifna::button>
                    <x-lifna::button type="submit" data-env-save>{{ $saveLabel }}</x-lifna::button>
                </div>
            </div>
        </x-lifna::card>
    </form>

    <x-lifna::disclosure :level="2" title="Using them in Drupal" summary="Read a value with getenv() in settings.php." data-env-var-snippet-card>
        <div class="space-y-3 p-5">
            <p class="text-sm text-fg-muted">Add this to web/sites/default/settings.php, with your own setting and variable names.</p>
            <x-lifna::log-viewer :log="$settingsSnippet" source="settings.php" :compact="true" maxHeight="max-h-40" data-env-var-snippet />
            <p class="text-sm text-fg-muted">If a name is set in more than one place, the environment's own value wins, then the one it was copied from (if
                shared), then site-wide.</p>
        </div>
    </x-lifna::disclosure>
</div>
<div id="env-var-toast" role="status" aria-live="polite"
    class="fixed bottom-6 left-1/2 z-50 hidden -translate-x-1/2 rounded-card border border-line bg-surface px-4 py-2 text-sm text-fg shadow-overlay"></div>
