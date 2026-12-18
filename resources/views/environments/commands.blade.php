<x-app-layout :title="$site->name . ' · ' . $env->name . ' · Build and deploy'" :currentSite="$site">
    @php
        $editors = [
            [
                'name' => 'build_commands',
                'title' => 'Build commands',
                'subtitle' =>
                    'The commands that build your code, such as Composer and front-end assets. They run before the release is activated, so leave the database alone here.',
                'value' => old('build_commands', $env->build_commands ?? \App\Models\Environment::DEFAULT_BUILD_COMMANDS),
                'default' => \App\Models\Environment::DEFAULT_BUILD_COMMANDS,
                'custom' => $env->build_commands !== null,
                'runsIn' => 'Isolated build container for release deploys, this environment\'s container for Git deploys',
                'icon' => 'lucide:hammer',
            ],
            [
                'name' => 'deploy_commands',
                'title' => 'Deploy commands',
                'subtitle' =>
                    'The commands that run in the ' .
                    $env->name .
                    ' container just before the new release goes live. Database updates, config import and cache rebuilds belong here.',
                'value' => old('deploy_commands', $env->deploy_commands ?? \App\Models\Environment::DEFAULT_DEPLOY_COMMANDS),
                'default' => \App\Models\Environment::DEFAULT_DEPLOY_COMMANDS,
                'custom' => $env->deploy_commands !== null,
                'runsIn' => 'The ' . $env->name . ' container, with its database and variables',
                'icon' => 'lucide:rocket',
            ],
        ];
    @endphp

    <x-page-header title="Settings" icon="lucide:sliders-horizontal" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
        ['label' => 'Settings', 'url' => route('environments.settings', [$site->slug, $env->slug])],
        ['label' => 'Build and deploy'],
    ]">
        <x-slot:meta><span>Commands for <span class="font-medium text-slate-700">{{ $env->name }}</span> only. Changes apply from the next
                deploy.</span></x-slot:meta>
    </x-page-header>

    @include('environments.partials.settings-open', ['current' => 'deployments'])

    @unless ($canEdit)
        <x-alert tone="info" class="mb-6">Only the site owner and agency admins can change these commands.</x-alert>
    @endunless

    <form method="POST" action="{{ route('environments.update-commands', [$site->slug, $env->slug]) }}" data-command-form class="space-y-6 pb-24">
        @csrf
        @method('PUT')

        @php
            $commandSource = $env->source;
            $inheriting = $commandSource !== null && (bool) old('inherit_commands', $env->inherit_commands);
        @endphp
        @if ($commandSource)
            <x-card>
                <input type="hidden" name="inherit_commands" value="0">
                <label class="flex cursor-pointer items-start gap-3 text-sm">
                    <input type="checkbox" name="inherit_commands" value="1" data-command-inherit="commands" @checked($inheriting)
                        @disabled(!$canEdit) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span>
                        <span class="block text-base font-semibold text-slate-900">Use {{ $commandSource->name }}'s build and deploy commands</span>
                        <span class="mt-1 block max-w-3xl text-slate-500">{{ $env->name }} was created from {{ $commandSource->name }}. While this is
                            ticked it runs the same commands and picks up changes made there. Untick to give it its own.</span>
                    </span>
                </label>
                <div data-command-inherited="commands" @class(['mt-5 grid gap-4 lg:grid-cols-2', 'hidden' => !$inheriting])>
                    @foreach (['Build commands' => $commandSource->effectiveBuildCommands(), 'Deploy commands' => $commandSource->effectiveDeployCommands()] as $heading => $script)
                        <div>
                            <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $heading }}</p>
                            <pre class="min-h-[6rem] overflow-x-auto whitespace-pre-wrap break-words rounded-xl bg-slate-900 px-4 py-3 font-mono text-sm leading-6 text-slate-100">{{ $script }}</pre>
                        </div>
                    @endforeach
                    <p class="text-sm lg:col-span-2">
                        <a href="{{ route('environments.commands', [$site->slug, $commandSource->slug]) }}"
                            class="font-medium text-purple-700 hover:text-purple-800">Edit {{ $commandSource->name }}'s commands</a>
                    </p>
                </div>
            </x-card>
        @endif

        <div data-command-own="commands" @class(['space-y-6', 'hidden' => $inheriting])>
            @foreach ($editors as $editor)
                <x-card>
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 id="{{ $editor['name'] }}-label" class="text-base font-semibold text-slate-900">{{ $editor['title'] }}</h2>
                                <x-badge :tone="$editor['custom'] ? 'purple' : 'neutral'" data-command-badge="{{ $editor['name'] }}">
                                    {{ $editor['custom'] ? 'Custom' : 'Lifna default' }}
                                </x-badge>
                            </div>
                            <p class="mt-1 max-w-3xl text-sm text-slate-500">{{ $editor['subtitle'] }}</p>
                        </div>
                        @if ($canEdit)
                            <x-button type="button" variant="ghost" size="sm" icon="lucide:rotate-ccw" data-command-restore="{{ $editor['name'] }}"
                                class="{{ $editor['custom'] ? '' : 'hidden' }} shrink-0">
                                Restore defaults
                            </x-button>
                        @endif
                    </div>

                    <div class="mt-4">
                        @include('environments.partials.command-editor', [
                            'name' => $editor['name'],
                            'value' => $editor['value'],
                            'default' => $editor['default'],
                            'readonly' => !$canEdit,
                        ])
                        <x-field-error :messages="$errors->get($editor['name'])" class="mt-2" />
                    </div>

                    <p id="{{ $editor['name'] }}-hint" class="mt-3 flex items-start gap-2 text-xs text-slate-500">
                        <iconify-icon icon="{{ $editor['icon'] }}" class="mt-px text-sm text-slate-400"></iconify-icon>
                        <span>Runs in: {{ $editor['runsIn'] }}.</span>
                    </p>

                    @if ($editor['name'] === 'build_commands' && $siteBuildSteps !== [])
                        <p class="mt-2 flex items-start gap-2 text-xs text-slate-500" data-site-build-steps>
                            <iconify-icon icon="lucide:list-plus" class="mt-px text-sm text-slate-400"></iconify-icon>
                            <span>
                                Then {{ count($siteBuildSteps) }} site-wide {{ Str::plural('step', count($siteBuildSteps)) }} for
                                {{ Str::lower(\App\Models\Site::BUILD_STEP_TYPES[$env->type] ?? $env->type) }}
                                environments{{ $site->inheritsProductionBuildSteps($env->type) ? ', the same as Production,' : '' }} from
                                <a href="{{ route('sites.settings', $site->slug) }}#build-commands"
                                    class="font-medium text-purple-700 hover:text-purple-800">Site
                                    settings</a>.
                            </span>
                        </p>
                    @endif
                </x-card>
            @endforeach
        </div>

        <x-card title="How commands run">
            <ul class="grid gap-3 text-sm text-slate-600 sm:grid-cols-2">
                <li class="flex gap-2"><iconify-icon icon="lucide:list-ordered" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Each line runs on its own as <code class="rounded bg-slate-100 px-1 font-mono text-xs">www-data</code> from the project root. The
                        first line
                        that fails stops the deploy and the live site stays as it was.</span>
                </li>
                <li class="flex gap-2"><iconify-icon icon="lucide:scroll-text" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Every command and its output appears in the deployment log. Lines starting with <code
                            class="rounded bg-slate-100 px-1 font-mono text-xs">#</code> are comments.</span>
                </li>
                <li class="flex gap-2"><iconify-icon icon="lucide:shield-check" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Commands only reach this site's own containers. Keep secrets in <a
                            href="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                            class="font-medium text-purple-700 hover:text-purple-800">Variables</a>, not here.</span>
                </li>
                <li class="flex gap-2"><iconify-icon icon="lucide:history" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span><code class="rounded bg-slate-100 px-1 font-mono text-xs">drush cim</code> is skipped while config/sync is empty. Every change is
                        recorded in the environment's activity.</span>
                </li>
            </ul>
        </x-card>

        @if ($canEdit)
            <div data-command-unsaved role="status" aria-live="polite"
                class="fixed bottom-6 left-1/2 z-40 hidden -translate-x-1/2 items-center gap-4 rounded-xl bg-slate-900 py-2.5 pl-4 pr-2.5 text-sm text-white shadow-xl shadow-slate-900/30">
                <span class="flex items-center gap-2">
                    <iconify-icon icon="lucide:circle-alert" class="text-lg text-amber-400"></iconify-icon>
                    <span data-command-unsaved-count>1 unsaved change</span>
                </span>
                <span class="flex items-center gap-2">
                    <button type="button" data-command-reset
                        class="rounded-lg border border-slate-700 px-3 py-1.5 text-sm font-semibold text-slate-100 transition-colors hover:bg-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-400">
                        Reset
                    </button>
                    <x-button size="sm" class="!px-4 !text-sm">Save</x-button>
                </span>
            </div>
        @endif
    </form>

    @vite('resources/js/command-editor.js')
    @include('environments.partials.settings-close')
</x-app-layout>
