@php
    $env = $settingsEnv;
    $settingsSnippet = "\$settings['example'] =\n  getenv('{$variables['exampleKey']}');";
    $scopeName = $env?->label() ?? 'Site-wide';
    $staged = $env?->envVarsAreStaged() ?? false;
    $saveLabel = match (true) {
        $env === null => 'Save',
        $staged => 'Save for next release',
        default => 'Save and restart ' . $env->label(),
    };
    $pendingKeys = $variables['pending'] ? array_merge($variables['pending']['added'], $variables['pending']['changed'], $variables['pending']['removed']) : [];
    $pendingCount = count($pendingKeys);
    $previewsExist = $settingsEnvironments->contains(fn($e) => $e->type === 'preview');
@endphp
<x-partials.environment-picker :environments="$settingsEnvironments" :env="$env" :keep="['tab' => 'variables']" :siteWide="true" label="Variables for" :note="$staged ? 'Releases are manual, so saved changes wait for the next one.' : null" />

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

<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
    <form method="POST" action="{{ $variables['bulkUrl'] }}" id="env-vars-form" data-env-form data-preview-url="{{ $variables['previewUrl'] }}"
        data-export-url="{{ $variables['exportUrl'] }}" data-inherited-from="{{ json_encode($variables['inheritedFrom']) }}"
        data-overridden-in="{{ json_encode($variables['overriddenIn']) }}" data-scope-name="{{ $scopeName }}" class="min-w-0 space-y-3">
        @csrf
        <input type="hidden" name="replace" value="1">

        <x-lifna::card data-env-card>
            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="env-vars-label" class="flex items-center gap-2 text-sm font-semibold text-fg">
                        {{ $env ? $env->label() . "'s own variables" : 'Site-wide variables' }}
                        <x-lifna::badge>{{ $variables['count'] }} set</x-lifna::badge>
                    </h2>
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
                <p id="env-vars-hint" class="text-xs text-fg-muted">Values show as {{ \App\Services\EnvVariableBulkEditor::MASK }} until you choose Reveal
                    values, and
                    are only
                    sent to your browser then. Lines left as {{ \App\Services\EnvVariableBulkEditor::MASK }} keep their saved value. Delete a line to remove
                    that
                    variable;
                    you confirm removals before anything changes.</p>

                <div class="flex flex-wrap items-center justify-end gap-3">
                    <span class="text-sm text-fg-muted" data-env-status role="status" aria-live="polite"></span>
                    <x-lifna::button variant="ghost" type="button" data-env-reset>Undo edits</x-lifna::button>
                    <x-lifna::button variant="secondary" icon="lucide:list-checks" type="button" data-env-review disabled>Review changes</x-lifna::button>
                </div>
            </div>
        </x-lifna::card>

        <x-lifna::card padding="p-0" class="hidden" data-env-review-panel tabindex="-1" aria-labelledby="env-review-h">
            <div class="border-b border-line px-4 py-3">
                <h3 id="env-review-h" class="text-sm font-semibold text-fg">Review changes</h3>
                <p class="text-xs text-fg-muted">Nothing is saved until you confirm.
                    @if ($staged)
                        Releases to {{ $env->label() }} are manual, so the change waits for the next one.
                    @endif
                </p>
            </div>
            <ul class="divide-y divide-line text-sm" data-env-review-list></ul>
            <div class="space-y-3 px-4 py-3">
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

    <aside class="space-y-5" aria-label="Inherited variables and sharing">
        @if ($env)
            <x-lifna::card>
                <h2 class="text-sm font-semibold text-fg">Inherited, not set here</h2>
                @if ($variables['inherited'] === [])
                    <p class="mt-1 text-xs text-fg-muted">{{ $env->label() }} inherits nothing it does not set itself.</p>
                @else
                    <p class="mt-1 text-xs text-fg-muted">{{ $env->label() }} also gets these. Override one to give {{ $env->label() }} its own value.</p>
                    <ul class="mt-3 divide-y divide-line" data-env-inherited>
                        @foreach ($variables['inherited'] as $row)
                            <li class="flex items-center justify-between gap-2 py-2">
                                <span class="min-w-0"><span class="block break-all font-mono text-xs text-fg">{{ $row['key'] }}</span><span
                                        class="block text-xs text-fg-muted">{{ $row['note'] === 'From project' ? 'From site-wide' : $row['note'] }}</span></span>
                                <x-lifna::button size="sm" variant="ghost" type="button" data-env-override="{{ $row['key'] }}"
                                    aria-label="Override {{ $row['key'] }}">Override</x-lifna::button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-lifna::card>
            <x-lifna::card data-env-sharing>
                <h2 class="text-sm font-semibold text-fg">Copies of {{ $env->label() }}</h2>
                <div class="mt-3 space-y-3">
                    <input type="hidden" name="env_vars_inheritable" value="0" form="env-vars-form">
                    <x-lifna::checkbox name="env_vars_inheritable" value="1" form="env-vars-form" :checked="(bool) $env->env_vars_inheritable" data-env-sharing-toggle
                        label="Environments copied from {{ $env->label() }} use these"
                        description="Test environments copied from it get these unless they set their own." />
                    <input type="hidden" name="share_env_vars_with_previews" value="0" form="env-vars-form">
                    <x-lifna::checkbox name="share_env_vars_with_previews" value="1" form="env-vars-form" :checked="(bool) $env->share_env_vars_with_previews" data-env-sharing-toggle
                        label="Previews use these too"
                        description="Off unless you turn it on, so a preview built from a pull request never gets {{ $env->label() }}'s secrets by itself." />
                </div>
            </x-lifna::card>
        @else
            <x-lifna::card>
                <h2 class="text-sm font-semibold text-fg">Where these go</h2>
                <p class="mt-1 text-xs text-fg-muted">Every environment gets site-wide variables unless it sets its own value, and that includes previews built
                    from pull requests. Keep Production's own passwords and keys under Production, not here. Environments pick up changes on
                    their next
                    restart.</p>
            </x-lifna::card>
        @endif
        <x-lifna::card data-env-var-snippet-card>
            <h2 class="text-sm font-semibold text-fg">Using them in Drupal</h2>
            <p class="mt-1 text-xs text-fg-muted">Read a value in web/sites/default/settings.php.</p>
            <x-lifna::log-viewer class="mt-3" :log="$settingsSnippet" source="settings.php" :compact="true" maxHeight="max-h-40" data-env-var-snippet />
        </x-lifna::card>
        <p class="text-xs text-fg-muted">Order: an environment's own value, then the one it was copied from (if shared), then site-wide. Values are stored
            encrypted.</p>
    </aside>
</div>
<div id="env-var-toast" role="status" aria-live="polite"
    class="fixed bottom-6 left-1/2 z-50 hidden -translate-x-1/2 rounded-card border border-line bg-surface px-4 py-2 text-sm text-fg shadow-overlay"></div>
