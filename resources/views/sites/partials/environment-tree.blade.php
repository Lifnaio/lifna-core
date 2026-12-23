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
    @php
        // Security runs make and remove their own branches, so they are not something to preview by choice.
        [$securityBranches, $openBranches] = $inactiveBranches->partition(fn(string $branch): bool => str_starts_with($branch, 'pilot/security/'));
        $testBranch = $site->git_develop_branch ?: 'develop';
        if (!$devEnv) {
            $openBranches = $openBranches->reject(fn(string $branch): bool => $branch === $testBranch);
        }
        $openBranches = $openBranches->values();
        $pickedBranch = (string) old('branch', $openBranches->first() ?? '');
        $typesBranch = !$openBranches->contains($pickedBranch);
    @endphp
    <section id="add-environment" aria-labelledby="add-environment-h" class="mt-8 scroll-mt-6">
        <h2 id="add-environment-h" class="text-sm font-semibold text-fg">Add an environment</h2>
        <p class="mb-3 mt-0.5 text-fg-muted">A separate copy of the site with its own address, to try changes without touching the live site.</p>
        @if (!$canAddEnv)
            <x-lifna::alert tone="info" :live="false" title="All {{ $previewMax }} test and preview slots are in use">
                Delete an environment from its settings to free one.
            </x-lifna::alert>
        @else
            <div @class(['grid items-start gap-4', 'lg:grid-cols-2' => !$devEnv])>
                @if (!$devEnv)
                    <x-lifna::card title="Test" subtitle="One lasting copy of Production, for checking changes before they go live." data-add-test>
                        <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                            @csrf
                            <p class="mb-4 text-fg-muted">Follows the <code class="break-all font-mono text-xs text-fg">{{ $testBranch }}</code> branch.</p>
                            <x-lifna::button type="submit" variant="secondary" icon="lucide:flask-conical">Create Test</x-lifna::button>
                        </form>
                    </x-lifna::card>
                @endif
                <x-lifna::card title="Preview a branch" subtitle="See one branch running. Delete it when you have finished." data-add-preview>
                    <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}" data-preview-form>
                        @csrf
                        <div @class(['grid gap-4', 'sm:grid-cols-2' => $devEnv])>
                            <div class="min-w-0">
                                <x-lifna::label for="{{ $openBranches->isEmpty() ? 'new-preview-branch' : 'new-preview-pick' }}">Branch</x-lifna::label>
                                @if ($openBranches->isNotEmpty())
                                    <x-lifna::select id="new-preview-pick" :name="$typesBranch ? null : 'branch'" data-branch-pick>
                                        @foreach ($openBranches as $branch)
                                            <option value="{{ $branch }}" @selected($branch === $pickedBranch)>{{ $branch }}</option>
                                        @endforeach
                                        <option value="" @selected($typesBranch)>Type another branch…</option>
                                    </x-lifna::select>
                                @endif
                                <x-lifna::input id="new-preview-branch" name="branch" value="{{ $typesBranch ? $pickedBranch : '' }}"
                                    placeholder="feature/my-branch" aria-label="Branch name" autocomplete="off" spellcheck="false" required :disabled="!$typesBranch"
                                    @class([
                                        'font-mono',
                                        'mt-2' => $openBranches->isNotEmpty(),
                                        'hidden' => !$typesBranch,
                                    ]) data-branch-type />
                                <x-field-error :messages="$errors->get('branch')" class="text-xs" />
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
                        </div>
                        <x-lifna::button type="submit" variant="secondary" icon="lucide:plus" class="mt-4">Create preview</x-lifna::button>
                    </form>
                </x-lifna::card>
            </div>
        @endif
        @if ($inactiveBranches->isNotEmpty())
            <p class="mt-3 text-xs text-fg-muted" data-inactive-branches>
                {{ $inactiveBranches->count() . ' ' . str('branch')->plural($inactiveBranches->count()) . ' on GitHub without an environment.' }}
                @if ($securityBranches->isNotEmpty())
                    {{ $securityBranches->count() === 1 ? '1 is' : $securityBranches->count() . ' are' }} left over from security updates and not listed here.
                @endif
            </p>
        @endif
    </section>
    @once
        <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
            // Only the control in use may send the branch, so the other gives up its name.
            document.querySelectorAll('[data-branch-pick]').forEach(pick => {
                const typed = pick.closest('form').querySelector('[data-branch-type]');
                const sync = focus => {
                    const typing = pick.value === '';
                    typing ? pick.removeAttribute('name') : pick.setAttribute('name', 'branch');
                    typed.disabled = !typing;
                    typed.classList.toggle('hidden', !typing);
                    if (typing && focus) typed.focus();
                };
                pick.addEventListener('change', () => sync(true));
                sync(false);
            });
        </script>
    @endonce
@endcan
