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
    // Security runs make and remove their own branches, so they are not something to activate by choice.
    [$securityBranches, $openBranches] = $inactiveBranches->partition(fn(string $branch): bool => str_starts_with($branch, 'pilot/security/'));
    $testBranch = $site->git_develop_branch ?: 'develop';
    // Test has its own row type, so its branch leads the list while Test does not exist yet.
    $openBranches = $openBranches->sortBy(fn(string $branch): int => !$devEnv && $branch === $testBranch ? 0 : 1)->values();
    // Test is created from its own row, so its branch is not offered for a preview until Test exists.
    $previewBranches = $openBranches->reject(fn(string $branch): bool => !$devEnv && $branch === $testBranch)->values();
    $branchesShown = 5;
    $canUpdate = auth()->user()?->can('update', $site) ?? false;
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
                <th scope="col" class="whitespace-nowrap px-4 py-2.5 font-medium">Last deploy</th>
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
                    <td data-label="Deploys" class="px-4 py-3 text-fg-muted">{{ $env->deploy_mode === 'manual' ? 'Manual' : 'On every push' }}</td>
                    <td data-label="Last deploy" class="whitespace-nowrap px-4 py-3 text-fg-muted">{{ $env->last_deploy_at?->diffForHumans() ?? 'Not yet' }}
                    </td>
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
            @if ($canUpdate)
                @foreach ($openBranches as $branch)
                    @php $asTest = !$devEnv && $branch === $testBranch; @endphp
                    <tr class="bg-subtle/60 text-fg-muted" data-branch-row="{{ $branch }}" @if ($loop->index >= $branchesShown) data-branch-extra @endif>
                        <td data-primary class="px-4 py-3">
                            <span class="inline-flex max-w-full items-center gap-2">
                                <iconify-icon icon="{{ $asTest ? 'lucide:flask-conical' : 'lucide:git-branch' }}" aria-hidden="true"></iconify-icon>
                                <span class="break-all">{{ $asTest ? 'Test' : $branch }}</span>
                            </span>
                        </td>
                        <td data-label="Status" class="whitespace-nowrap px-4 py-3">Not active</td>
                        <td data-label="Branch" @class([
                            'break-all px-4 py-3 font-mono text-xs',
                            'max-sm:hidden' => !$asTest,
                        ])>{{ $branch }}</td>
                        <td class="px-4 py-3 max-sm:hidden"></td>
                        <td class="px-4 py-3 max-sm:hidden"></td>
                        <td data-actions class="px-4 py-3 text-right">
                            <form method="POST"
                                action="{{ $asTest ? route('environments.create-develop', $site->slug) : route('environments.create-preview', $site->slug) }}">
                                @csrf
                                @unless ($asTest)
                                    <input type="hidden" name="branch" value="{{ $branch }}">
                                @endunless
                                <x-lifna::button type="submit" variant="secondary" size="sm" :disabled="!$canAddEnv"
                                    aria-label="Activate {{ $branch }}">Activate</x-lifna::button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            @endif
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
    @if ($canUpdate && $openBranches->count() > $branchesShown)
        <x-lifna::button size="sm" variant="secondary" type="button" class="mt-3 hidden" data-branch-more aria-expanded="false"
            data-more="{{ 'Show all ' . $openBranches->count() . ' branches' }}"
            data-less="Show fewer branches">{{ 'Show all ' . $openBranches->count() . ' branches' }}</x-lifna::button>
        <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
            // Without scripts every branch stays in view.
            document.addEventListener('DOMContentLoaded', () => {
                const button = document.querySelector('[data-branch-more]');
                const show = open => {
                    document.querySelectorAll('[data-branch-extra]').forEach(row => row.hidden = !open);
                    button.setAttribute('aria-expanded', String(open));
                    button.textContent = open ? button.dataset.less : button.dataset.more;
                };
                button.classList.remove('hidden');
                button.addEventListener('click', () => show(button.getAttribute('aria-expanded') !== 'true'));
                show(false);
            });
        </script>
    @endif
    <p class="mt-3 text-xs text-fg-muted" id="test-slots" data-test-slots>
        {{ $customerTestEnvs->count() . ' of ' . $previewMax . ' test and preview environments in use.' }}
        @if ($canUpdate && !$canAddEnv)
            Delete one from its settings to activate another branch.
        @elseif ($canUpdate && $openBranches->isNotEmpty())
            Activate makes a separate copy of Production on that branch, with its own address. The live site is not touched.
        @endif
        @if ($canUpdate && $securityBranches->isNotEmpty())
            <span
                data-security-branches>{{ $securityBranches->count() . ' ' . str('branch')->plural($securityBranches->count()) . ' left over from security updates ' . ($securityBranches->count() === 1 ? 'is' : 'are') . ' not listed.' }}</span>
        @endif
    </p>
@endif

@if ($canUpdate && $canAddEnv)
    {{-- For what the rows above can't do: data from somewhere other than Production. A branch is always picked, never typed, so it is sure to exist. --}}
    <x-lifna::disclosure id="add-environment" class="mt-6" title="Create a preview" :level="2" :open="$previewBranches->isEmpty() || $errors->hasAny(['branch', 'source'])"
        summary="Pick a branch and the environment to copy data from">
        <div class="space-y-5 p-4 sm:px-5">
            @if (!$devEnv && !$openBranches->contains($testBranch))
                <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}"
                    class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-5" data-add-test>
                    @csrf
                    <p class="min-w-0 flex-1 basis-64 text-fg-muted">Test is one lasting copy of Production, on the
                        <code class="break-all font-mono text-xs text-fg">{{ $testBranch }}</code> branch, for checking changes before they go live.
                    </p>
                    <x-lifna::button type="submit" variant="secondary" icon="lucide:flask-conical">Create Test</x-lifna::button>
                </form>
            @endif
            @if ($previewBranches->isEmpty())
                <div id="new-preview-branch" class="flex flex-wrap items-center justify-between gap-3" data-no-preview-branches>
                    <p class="min-w-0 flex-1 basis-64 text-fg-muted">
                        {{ empty($branches)
                            ? "Lifna couldn't read this site's branches. Check that its repository is connected, then try again."
                            : 'There is no other branch to preview. Push a new branch to the repository, then check again.' }}
                    </p>
                    <x-lifna::button variant="secondary" icon="lucide:refresh-cw" :href="route('sites.environments', $site->slug)">Check again</x-lifna::button>
                </div>
            @else
                <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}"
                    class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-start" data-add-preview>
                    @csrf
                    <div id="new-preview-branch" class="min-w-0 scroll-mt-20">
                        <x-lifna::combobox id="new-preview-branch-picker" name="branch" label="Branch" placeholder="Choose a branch"
                            emptyLabel="No branch matches" :options="$previewBranches->map(fn(string $branch): array => ['value' => $branch, 'label' => $branch])->all()" :value="$previewBranches->contains(old('branch')) ? old('branch') : null" :error="$errors->get('branch')" />
                    </div>
                    <div class="min-w-0">
                        <x-lifna::label for="new-preview-source">Copy data from</x-lifna::label>
                        <x-lifna::select id="new-preview-source" name="source">
                            @foreach ($sourceOptions as $sourceEnv)
                                <option value="{{ $sourceEnv->slug }}" @selected(old('source', $prodEnv?->slug) === $sourceEnv->slug)>{{ $overview->environmentLabel($sourceEnv) }}</option>
                            @endforeach
                        </x-lifna::select>
                        <x-field-error :messages="$errors->get('source')" class="text-xs" />
                    </div>
                    <x-lifna::button type="submit" variant="secondary" icon="lucide:plus" class="sm:mt-6">Create preview</x-lifna::button>
                </form>
            @endif
        </div>
    </x-lifna::disclosure>
@endif
