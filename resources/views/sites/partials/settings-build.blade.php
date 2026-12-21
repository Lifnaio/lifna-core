@php
    $env = $settingsEnv;
    $source = $env->source instanceof \App\Models\Environment ? $env->source : null;
    $canEdit = auth()->user()?->can('update', $site) ?? false;
    $typeLabels = ['production' => 'Production', 'development' => 'Test', 'preview' => 'preview'];
    $stepType = array_key_exists($env->type, \App\Models\Site::BUILD_STEP_TYPES) ? $env->type : 'production';
    $stepGroup = ['production' => 'Production', 'development' => 'every Test environment', 'preview' => 'every preview'][$stepType];
    $inheritBuild = $source !== null && (bool) old('inherit_build_commands', $env->inherit_build_commands);
    $inheritDeploy = $source !== null && (bool) old('inherit_deploy_commands', $env->inherit_deploy_commands);
    $inheritSteps = $stepType !== 'production' && (bool) old('build_steps_inherit', $site->inheritsProductionBuildSteps($stepType));
    $blocks = [
        [
            'key' => 'build',
            'name' => 'build_commands',
            'title' => 'Build commands',
            'what' => 'Build your code, such as Composer. They run before the release goes live, so leave the database alone here.',
            'runsIn' => 'an isolated build container for release deploys, or ' . $env->label() . "'s own container for Git deploys",
            'icon' => 'lucide:hammer',
            'value' => old('build_commands', $env->build_commands ?? \App\Models\Environment::DEFAULT_BUILD_COMMANDS),
            'default' => \App\Models\Environment::DEFAULT_BUILD_COMMANDS,
            'custom' => $env->build_commands !== null,
            'field' => 'build_commands',
            'inheritField' => 'inherit_build_commands',
            'inheriting' => $inheritBuild,
            'from' => $source,
            'fromName' => $source?->label(),
            'fromScript' => $source?->effectiveBuildCommands(),
            'fromUrl' => $source ? route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $source->slug]) : null,
        ],
        [
            'key' => 'steps',
            'name' => 'site_build_steps',
            'title' => 'Site-wide build steps',
            'what' => 'Extra steps after the build commands, such as front-end assets. Shared by ' . $stepGroup . '.',
            'runsIn' => 'the same place, straight after the build commands',
            'icon' => 'lucide:list-plus',
            'value' => old('build_steps', $site->ownBuildStepsFor($stepType)),
            'default' => '',
            'custom' => $site->ownBuildStepsFor($stepType) !== '',
            'field' => 'build_steps',
            'inheritField' => $stepType === 'production' ? null : 'build_steps_inherit',
            'inheriting' => $inheritSteps,
            'from' => $stepType === 'production' ? null : $site->productionEnvironment,
            'fromName' => 'Production',
            'fromScript' => $site->ownBuildStepsFor('production'),
            'fromUrl' => $site->productionEnvironment
                ? route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $site->productionEnvironment->slug])
                : null,
        ],
        [
            'key' => 'deploy',
            'name' => 'deploy_commands',
            'title' => 'Deploy commands',
            'what' => 'Run just before the new release goes live. Database updates, config import and cache rebuilds belong here.',
            'runsIn' => $env->label() . "'s own container, with its own database and variables",
            'icon' => 'lucide:rocket',
            'value' => old('deploy_commands', $env->deploy_commands ?? \App\Models\Environment::DEFAULT_DEPLOY_COMMANDS),
            'default' => \App\Models\Environment::DEFAULT_DEPLOY_COMMANDS,
            'custom' => $env->deploy_commands !== null,
            'field' => 'deploy_commands',
            'inheritField' => 'inherit_deploy_commands',
            'inheriting' => $inheritDeploy,
            'from' => $source,
            'fromName' => $source?->label(),
            'fromScript' => $source?->effectiveDeployCommands(),
            'fromUrl' => $source ? route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $source->slug]) : null,
        ],
    ];
@endphp
<x-partials.environment-picker :environments="$settingsEnvironments" :env="$env" :keep="['tab' => 'build']" />

<p class="mb-5 max-w-3xl text-fg-muted">Every release runs these in order: build commands, then site-wide build steps, then deploy commands.
    @if ($source)
        {{ $env->label() }} was copied from {{ $source->label() }} and can use its commands or its own, one by one.
    @endif
</p>

@unless ($canEdit)
    <x-lifna::alert tone="info" class="mb-5">Only the site owner and agency admins can change these commands.</x-lifna::alert>
@endunless

<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
    <form method="POST" action="{{ route('sites.build-settings.update', $site->slug) }}" data-command-form class="min-w-0 space-y-5" data-build-settings>
        @csrf
        @method('PUT')
        <input type="hidden" name="env" value="{{ $env->slug }}">

        @foreach ($blocks as $n => $block)
            @php
                $canInherit = $block['inheritField'] !== null && $block['from'] !== null;
                $inheriting = $canInherit && $block['inheriting'];
            @endphp
            <x-lifna::card data-build-block="{{ $block['key'] }}">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 id="{{ $block['name'] }}-label" class="text-base font-semibold text-fg"><span
                                    class="mr-1 text-fg-muted">{{ $n + 1 }}.</span>{{ $block['title'] }}</h2>
                            @if ($canInherit)
                                <span data-command-choice-badge="{{ $block['key'] }}">
                                    <x-lifna::badge data-when="inherit" @class(['hidden' => !$inheriting])>Same as {{ $block['fromName'] }}</x-lifna::badge>
                                    <x-lifna::badge tone="accent" data-when="own" @class(['hidden' => $inheriting])>{{ $env->label() }}'s own</x-lifna::badge>
                                </span>
                            @else
                                <x-lifna::badge :tone="$block['custom'] ? 'accent' : 'neutral'"
                                    data-command-badge="{{ $block['name'] }}">{{ $block['custom'] ? 'Custom' : 'Lifna default' }}</x-lifna::badge>
                            @endif
                        </div>
                        <p class="mt-1 max-w-2xl text-sm text-fg-muted">{{ $block['what'] }}</p>
                    </div>
                    @if ($canEdit && $canInherit)
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:undo-2" type="button" data-command-use-inherited="{{ $block['key'] }}"
                            @class(['shrink-0', 'hidden' => $inheriting])>Go back to {{ $block['fromName'] }}'s</x-lifna::button>
                    @elseif ($canEdit && $block['default'] !== '')
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:rotate-ccw" type="button" data-command-restore="{{ $block['name'] }}"
                            @class(['shrink-0', 'hidden' => !$block['custom']])>Restore defaults</x-lifna::button>
                    @endif
                </div>

                @if ($canInherit)
                    <fieldset class="mt-4">
                        <legend class="sr-only">Where {{ $env->label() }} gets its {{ Str::lower($block['title']) }}</legend>
                        <input type="hidden" name="{{ $block['inheritField'] }}" value="0">
                        <div class="flex flex-col gap-2 sm:flex-row sm:gap-6">
                            <x-lifna::radio name="{{ $block['inheritField'] }}" value="1" label="Use {{ $block['fromName'] }}'s"
                                description="Follows any change made on {{ $block['fromName'] }}." :checked="$inheriting" :disabled="!$canEdit"
                                data-command-choice="{{ $block['key'] }}" />
                            <x-lifna::radio name="{{ $block['inheritField'] }}" value="0" label="Use its own" description="Starts as a copy you can edit."
                                :checked="!$inheriting" :disabled="!$canEdit" data-command-choice="{{ $block['key'] }}" />
                        </div>
                    </fieldset>
                    <div data-command-inherited="{{ $block['key'] }}" @class(['mt-4', 'hidden' => !$inheriting])>
                        <pre class="min-h-[6rem] overflow-x-auto whitespace-pre-wrap break-words rounded-xl bg-slate-900 px-4 py-3 font-mono text-sm leading-6 text-slate-100 opacity-80"
                            aria-label="{{ $block['fromName'] }}'s {{ Str::lower($block['title']) }}">{{ $block['fromScript'] !== '' ? $block['fromScript'] : '# Nothing extra' }}</pre>
                    </div>
                @endif

                <div data-command-own="{{ $block['key'] }}" @class(['mt-4', 'hidden' => $inheriting])>
                    @include('environments.partials.command-editor', [
                        'name' => $block['name'],
                        'field' => $block['field'],
                        'value' => $block['value'],
                        'default' => $block['default'],
                        'readonly' => !$canEdit,
                    ])
                    <x-field-error :messages="$errors->get($block['field'])" class="mt-2" />
                </div>

                <p id="{{ $block['name'] }}-hint" class="mt-3 flex items-start gap-2 text-xs text-fg-muted">
                    <iconify-icon icon="{{ $block['icon'] }}" class="mt-px text-sm text-fg-subtle" aria-hidden="true"></iconify-icon>
                    <span>Runs in {{ $block['runsIn'] }}.@if ($canInherit && $block['fromUrl'])
                            <span data-command-inherited="{{ $block['key'] }}" @class(['hidden' => !$inheriting])><x-lifna::link :href="$block['fromUrl']">Edit
                                    {{ $block['fromName'] }}'s</x-lifna::link></span>
                        @endif
                    </span>
                </p>
            </x-lifna::card>
        @endforeach

        @if ($canEdit)
            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-line pt-4">
                <span class="text-sm text-fg-muted" data-command-unsaved-count role="status" aria-live="polite">Saved commands apply from the next
                    release.</span>
                <x-lifna::button variant="secondary" type="button" data-command-reset>Undo changes</x-lifna::button>
                <x-lifna::button type="submit" data-build-save>Save</x-lifna::button>
            </div>
        @endif
    </form>

    <aside class="space-y-5" aria-label="How releases start">
        <x-lifna::card>
            <h2 class="text-sm font-semibold text-fg">How releases start</h2>
            <p class="mt-1 text-xs text-fg-muted">Separate from the commands here. Using another environment's commands never changes this.</p>
            <dl class="mt-3 divide-y divide-line text-sm">
                @foreach ($settingsEnvironments as $listed)
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="min-w-0 truncate text-fg-muted">{{ $listed->label() }}</dt>
                        <dd class="shrink-0"><x-lifna::badge :tone="$listed->isProduction() && $listed->isManualDeploy() ? 'warning' : 'neutral'">{{ $listed->isManualDeploy() ? 'By hand' : 'On every push' }}</x-lifna::badge>
                        </dd>
                    </div>
                @endforeach
            </dl>
            <x-lifna::button size="sm" variant="secondary" :href="route('sites.environments', $site->slug)" class="mt-3 w-full justify-center">Change on Environments</x-lifna::button>
        </x-lifna::card>
        <x-lifna::card>
            <h2 class="flex items-center gap-2 text-sm font-semibold text-fg"><iconify-icon icon="lucide:shield-check" class="text-fg-muted"
                    aria-hidden="true"></iconify-icon>Kept apart</h2>
            <ul class="mt-2 list-disc space-y-1.5 pl-4 text-xs text-fg-muted">
                <li>Commands always run in the environment being released, never in the one they were copied from.</li>
                <li>Each environment has its own database and database login, so Test and previews cannot reach Production's database.</li>
                <li>Previews only get Production's variables if you turn that on under Variables and secrets.</li>
            </ul>
        </x-lifna::card>
    </aside>
</div>
