{{-- The environments table: Production first, then test and preview copies, then Pilot's temporary security copies. --}}
@php
    $overview = app(\App\Services\SiteOverview::class);
    $notLiveEnvs = $overview->notLiveEnvironments($site);
    $customerTestEnvs = collect([$devEnv])
        ->filter()
        ->merge($previews);
    $rows = collect([$prodEnv])
        ->filter()
        ->merge($customerTestEnvs)
        ->merge($pilotUpdateEnvs);
    $canAddEnv = $site->canAddTestEnvironment();
    $canDeploy = auth()->user()?->can('deploy', $site) ?? false;
    $sourceOptions = $envs
        ->whereIn('type', ['production', 'development', 'preview'])
        ->sortBy(fn($env) => sprintf('%02d-%s', ['production' => 0, 'development' => 1, 'preview' => 2][$env->type] ?? 9, $env->name))
        ->values();
    $icons = [
        'production' => 'lucide:globe',
        'development' => 'lucide:flask-conical',
        'preview' => 'lucide:git-pull-request',
        'update' => 'lucide:shield-check',
    ];
@endphp
@if ($rows->isEmpty())
    <div class="rounded-card border border-line bg-surface">
        <x-empty-state icon="lucide:git-branch" title="No environments yet" description="Production is created with the site." />
    </div>
@else
    <x-lifna::table caption="Environments" data-environment-table>
        <thead class="border-b border-line text-left text-xs text-fg-muted">
            <tr>
                <th scope="col" class="px-4 py-2.5 font-medium">Environment</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Branch</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Deploys</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Last deploy</th>
                <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @foreach ($rows as $env)
                @php
                    $label = $overview->environmentLabel($env);
                    [$tone, $state] = match ($env->status) {
                        'active' => $notLiveEnvs[$env->id] ?? ['success', 'Live'],
                        'provisioning' => ['info', 'Being created'],
                        'deploying' => ['info', 'Deploying'],
                        'failed' => ['danger', 'Failed'],
                        'stopped' => ['neutral', 'Stopped'],
                        default => ['neutral', ucfirst(str_replace('_', ' ', (string) $env->status))],
                    };
                    $host = $env->isProduction() ? $site->default_domain_url : $env->url;
                    $note = match (true) {
                        $env->type === 'update' => 'Prepared by a security update run, removed when it finishes. Does not use a test slot.',
                        !$env->isProduction() && $env->source !== null => 'Copied from ' . $overview->environmentLabel($env->source),
                        default => null,
                    };
                @endphp
                <tr class="max-sm:relative" data-environment-row="{{ $env->slug }}">
                    <td data-primary class="px-4 py-3 max-sm:!pr-10">
                        <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}"
                            class="inline-flex max-w-full items-center gap-2 font-medium text-fg hover:underline hover:underline-offset-4">
                            <iconify-icon icon="{{ $icons[$env->type] ?? 'lucide:box' }}" class="text-fg-muted"
                                aria-hidden="true"></iconify-icon>{{ $label }}
                        </a>
                        @if ($host)
                            <span class="mt-0.5 block break-all font-mono text-xs text-fg-muted">{{ preg_replace('#^https?://#', '', $host) }}</span>
                        @endif
                        @if ($note)
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $note }}</span>
                        @endif
                    </td>
                    <td data-label="Status" class="px-4 py-3">
                        <span class="flex flex-wrap items-center gap-1.5">
                            <x-lifna::badge :tone="$tone" :pulse="$tone === 'info'">{{ $state }}</x-lifna::badge>
                            @if ($env->pendingDeployments->isNotEmpty())
                                <x-lifna::badge data-env-deploy-ready>Deploy waiting</x-lifna::badge>
                            @endif
                        </span>
                    </td>
                    <td data-label="Branch" class="break-all px-4 py-3 font-mono text-xs">{{ $env->branch }}</td>
                    <td data-label="Deploys" class="px-4 py-3 text-fg-muted">{{ $env->deploy_mode === 'manual' ? 'Released by hand' : 'On every push' }}</td>
                    <td data-label="Last deploy" class="px-4 py-3 text-fg-muted">{{ $env->last_deploy_at?->diffForHumans() ?? 'Not yet' }}</td>
                    <td data-actions class="px-4 py-3 text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                        <x-lifna::dropdown id="env-actions-{{ $env->slug }}" icon="lucide:ellipsis" ariaLabel="Actions for {{ $label }}"
                            align="right" size="sm" variant="ghost">
                            @if ($env->status === 'active')
                                <x-lifna::dropdown-item :href="route('environments.open', [$site->slug, $env->slug])" icon="lucide:external-link" target="_blank"
                                    rel="noopener">Visit</x-lifna::dropdown-item>
                            @endif
                            @if ($canDeploy && $env->type !== 'update')
                                <x-lifna::dropdown-item data-submits="deploy-{{ $env->slug }}" icon="lucide:rocket">Deploy</x-lifna::dropdown-item>
                            @endif
                            @can('update', $site)
                                <x-lifna::dropdown-item :href="route('environments.show', [$site->slug, $env->slug]) . '#copy-data'" icon="lucide:copy">Copy data from…</x-lifna::dropdown-item>
                            @endcan
                            <x-lifna::dropdown-item :href="route('environments.show', [$site->slug, $env->slug])" icon="lucide:layout-dashboard">Open environment</x-lifna::dropdown-item>
                            @can('update', $site)
                                <x-lifna::dropdown-item :href="route('environments.show', [$site->slug, $env->slug]) . '#settings'" icon="lucide:settings">Environment settings</x-lifna::dropdown-item>
                            @endcan
                        </x-lifna::dropdown>
                        @if ($canDeploy && $env->type !== 'update')
                            <form id="deploy-{{ $env->slug }}" method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}"
                                data-deploy-form hidden>@csrf</form>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-lifna::table>
    @once
        <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
            // A menu item cannot be a submit button, so it submits the hidden form it names.
            document.addEventListener('click', event => {
                const item = event.target.closest('[data-submits]');
                if (item) document.getElementById(item.dataset.submits)?.requestSubmit();
            });
        </script>
    @endonce
    <p class="mt-3 text-xs text-fg-muted" data-test-slots>{{ $customerTestEnvs->count() }} of {{ $previewMax }} test and preview environments in use.</p>
@endif

@can('update', $site)
    <section id="add-environment" aria-labelledby="add-environment-h" class="mt-8 scroll-mt-6">
        <h2 id="add-environment-h" class="mb-3 text-sm font-semibold text-fg">Add an environment</h2>
        <div class="rounded-card border border-line bg-surface p-4">
            @if (!$canAddEnv)
                <p class="text-fg-muted">All {{ $previewMax }} test and preview slots are in use. Delete an environment from its settings to free one.</p>
            @elseif (!$devEnv)
                <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}" class="flex flex-wrap items-center justify-between gap-3">
                    @csrf
                    <p class="text-fg-muted">Create Test, a copy of Production on the {{ $site->git_develop_branch ?: 'develop' }} branch, to try changes before
                        they go live.</p>
                    <x-button type="submit" variant="secondary" icon="lucide:flask-conical">Create Test</x-button>
                </form>
            @else
                <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <div class="min-w-0 flex-1 basis-56">
                        <x-lifna::label for="new-preview-branch">Branch</x-lifna::label>
                        <x-lifna::input id="new-preview-branch" name="branch" placeholder="feature/my-branch" required
                            list="lifna-branches-{{ $site->slug }}" />
                        @if (!empty($branches))
                            <datalist id="lifna-branches-{{ $site->slug }}">
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch }}"></option>
                                @endforeach
                            </datalist>
                        @endif
                    </div>
                    <div class="w-full sm:w-56">
                        <x-lifna::label for="new-preview-source">Copy data from</x-lifna::label>
                        <x-lifna::select id="new-preview-source" name="source">
                            @foreach ($sourceOptions as $sourceEnv)
                                <option value="{{ $sourceEnv->slug }}">{{ $overview->environmentLabel($sourceEnv) }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <x-button type="submit" variant="secondary" icon="lucide:plus">Add preview</x-button>
                </form>
            @endif

            @if ($inactiveBranches->isNotEmpty())
                <div class="mt-4 border-t border-line pt-4" data-inactive-branches>
                    <p class="mb-2 text-sm font-medium text-fg">
                        {{ $inactiveBranches->count() . ' ' . str('branch')->plural($inactiveBranches->count()) . ' on GitHub without an environment' }}</p>
                    <ul class="divide-y divide-line">
                        @foreach ($inactiveBranches as $branch)
                            <li class="flex flex-wrap items-center justify-between gap-3 py-2">
                                <code class="break-all font-mono text-xs text-fg">{{ $branch }}</code>
                                @if (!$canAddEnv)
                                    <span class="text-xs text-fg-muted">No free slot</span>
                                @elseif ($branch === $site->git_develop_branch && !$devEnv)
                                    <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                                        @csrf
                                        <x-button type="submit" variant="secondary" size="sm" icon="lucide:play">Activate</x-button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}"
                                        class="flex flex-wrap items-center gap-2">
                                        @csrf
                                        <input type="hidden" name="branch" value="{{ $branch }}">
                                        <label for="source-{{ md5($branch) }}" class="text-xs text-fg-muted">from</label>
                                        <x-lifna::select id="source-{{ md5($branch) }}" name="source" class="w-auto">
                                            @foreach ($sourceOptions as $sourceEnv)
                                                <option value="{{ $sourceEnv->slug }}" @selected($sourceEnv->isProduction())>{{ $overview->environmentLabel($sourceEnv) }}
                                                </option>
                                            @endforeach
                                        </x-lifna::select>
                                        <x-button type="submit" variant="secondary" size="sm" icon="lucide:play">Activate</x-button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </section>
@endcan
