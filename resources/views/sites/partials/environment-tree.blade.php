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
    $groups = collect([
        ['key' => 'lasting', 'title' => null, 'hint' => null, 'rows' => collect([$prodEnv, $devEnv])->filter()],
        ['key' => 'previews', 'title' => 'Previews', 'hint' => 'Temporary copies, one for each branch.', 'rows' => $previews],
        [
            'key' => 'updates',
            'title' => 'Security updates',
            'hint' => 'Made and removed by Lifna while it tests an update. They do not use a test slot.',
            'rows' => $pilotUpdateEnvs,
        ],
    ])->filter(fn(array $group): bool => $group['rows']->isNotEmpty());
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
                <th scope="col" class="whitespace-nowrap px-4 py-2.5 font-medium">Last deploy</th>
                <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        @foreach ($groups as $group)
            <tbody class="divide-y divide-line border-b border-line last:border-b-0" data-environment-group="{{ $group['key'] }}">
                @if ($group['title'])
                    <tr class="bg-subtle/60">
                        <th scope="rowgroup" colspan="5" class="px-4 py-2 text-left text-xs font-normal text-fg-muted max-sm:block max-sm:p-0">
                            <span class="font-medium text-fg">{{ $group['title'] }}</span> · {{ $group['hint'] }}
                        </th>
                    </tr>
                @endif
                @foreach ($group['rows'] as $env)
                    @php
                        // The group already says it is a preview, so the row leads with its own name.
                        $label = in_array($env->type, ['preview', 'update'], true) ? $env->name : $overview->environmentLabel($env);
                        [$tone, $state] = $overview->environmentState($env, $notLiveEnvs);
                        $host = $env->isProduction() ? $site->default_domain_url : $env->url;
                        $note =
                            !$env->isProduction() && $env->type !== 'update' && $env->source !== null
                                ? 'Copied from ' . $overview->environmentLabel($env->source)
                                : null;
                    @endphp
                    <tr class="max-sm:relative" data-environment-row="{{ $env->slug }}">
                        <td data-primary class="px-4 py-3 max-sm:!pr-10">
                            <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}"
                                class="inline-flex max-w-full items-center gap-2 font-medium text-fg hover:underline hover:underline-offset-4">
                                <iconify-icon icon="{{ $icons[$env->type] ?? 'lucide:box' }}" class="text-fg-muted" aria-hidden="true"></iconify-icon><span
                                    class="min-w-0 break-words">{{ $label }}</span>
                            </a>
                            @if ($host)
                                <span
                                    class="mt-0.5 block max-w-[22rem] truncate sm:max-w-[10rem] lg:max-w-[12rem] xl:max-w-[22rem] font-mono text-xs text-fg-muted"
                                    title="{{ $host }}">{{ preg_replace('#^https?://#', '', $host) }}</span>
                            @endif
                            @if ($note)
                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $note }}</span>
                            @endif
                        </td>
                        <td data-label="Status" class="px-4 py-3">
                            <span class="flex flex-wrap items-center gap-1.5">
                                <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-fg"><x-lifna::status-dot :tone="$tone"
                                        :label="$state" />{{ $state }}</span>
                                @if ($env->pendingDeployments->isNotEmpty())
                                    <x-lifna::badge data-env-deploy-ready>Deploy waiting</x-lifna::badge>
                                @endif
                            </span>
                        </td>
                        <td data-label="Branch" class="px-4 py-3">
                            <span class="min-w-0">
                                <span class="block max-w-[14rem] truncate sm:max-w-[7rem] lg:max-w-[9rem] xl:max-w-[14rem] font-mono text-xs text-fg"
                                    title="{{ $env->branch }}">{{ $env->branch }}</span>
                                <span
                                    class="block text-xs text-fg-muted">{{ $env->isManualDeploy() ? 'Deploys when released' : 'Deploys on every push' }}</span>
                            </span>
                        </td>
                        <td data-label="Last deploy" class="px-4 xl:whitespace-nowrap py-3 text-fg-muted">
                            {{ $env->last_deploy_at?->diffForHumans() ?? 'Not yet' }}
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
        @endforeach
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
    <p class="mt-3 text-xs text-fg-muted" id="test-slots" data-test-slots>
        {{ $customerTestEnvs->count() . ' of ' . $previewMax . ' test and preview environments in use.' }}
        @if ($canUpdate && !$canAddEnv)
            Delete one from its settings to add another.
        @endif
        @if ($canUpdate && $securityBranches->isNotEmpty())
            <span
                data-security-branches>{{ $securityBranches->count() . ' ' . str('branch')->plural($securityBranches->count()) . ' left over from security updates ' . ($securityBranches->count() === 1 ? 'is' : 'are') . ' not listed.' }}</span>
        @endif
    </p>
@endif

@if ($canUpdate && $openBranches->isNotEmpty())
    <section class="mt-8" aria-labelledby="branches-h" data-open-branches>
        <h2 id="branches-h" class="text-sm font-semibold text-fg">Branches without an environment</h2>
        <p class="mb-3 mt-0.5 text-sm text-fg-muted">Adding one copies Production onto that branch, with its own address. The live site is not touched.</p>
        <ul class="divide-y divide-line rounded-card border border-line bg-surface">
            @foreach ($openBranches as $branch)
                @php $asTest = !$devEnv && $branch === $testBranch; @endphp
                <li class="flex items-center justify-between gap-4 px-4 py-2.5" data-branch-row="{{ $branch }}"
                    @if ($loop->index >= $branchesShown) data-branch-extra @endif>
                    <span class="flex min-w-0 items-center gap-2">
                        <iconify-icon icon="{{ $asTest ? 'lucide:flask-conical' : 'lucide:git-branch' }}" class="text-fg-muted"
                            aria-hidden="true"></iconify-icon>
                        <span class="truncate font-mono text-xs text-fg" title="{{ $branch }}">{{ $branch }}</span>
                    </span>
                    <form method="POST" class="shrink-0"
                        action="{{ $asTest ? route('environments.create-develop', $site->slug) : route('environments.create-preview', $site->slug) }}">
                        @csrf
                        @unless ($asTest)
                            <input type="hidden" name="branch" value="{{ $branch }}">
                        @endunless
                        <x-lifna::button type="submit" variant="secondary" size="sm" :disabled="!$canAddEnv"
                            aria-label="{{ $asTest ? 'Create Test from ' . $branch : 'Create a preview of ' . $branch }}">{{ $asTest ? 'Create Test' : 'Create preview' }}</x-lifna::button>
                    </form>
                </li>
            @endforeach
        </ul>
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
    </section>
@endif

@if ($canUpdate && $canAddEnv)
    {{-- A branch is always picked, never typed, so it is sure to exist. --}}
    <x-lifna::dialog id="add-environment" title="Add environment"
        description="A separate copy of the site with its own address. The live site is not touched." size="lg" :data-open-now="$errors->hasAny(['branch', 'source']) ? '1' : null">
        <div class="space-y-5">
            @if (!$devEnv && !$openBranches->contains($testBranch))
                <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}"
                    class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-5" data-add-test>
                    @csrf
                    <div class="min-w-0 flex-1 basis-64">
                        <h3 class="font-medium text-fg">Test</h3>
                        <p class="mt-0.5 text-fg-muted">One lasting copy of Production on the <code
                                class="break-all font-mono text-xs text-fg">{{ $testBranch }}</code>
                            branch, for checking changes before they go live.</p>
                    </div>
                    <x-lifna::button type="submit" variant="secondary" icon="lucide:flask-conical">Create Test</x-lifna::button>
                </form>
            @endif
            @if ($previewBranches->isEmpty())
                <div class="flex flex-wrap items-center justify-between gap-3" data-no-preview-branches>
                    <p class="min-w-0 flex-1 basis-64 text-fg-muted">
                        {{ empty($branches)
                            ? "Lifna couldn't read this site's branches. Check that its repository is connected, then try again."
                            : 'There is no other branch to preview. Push a new branch to the repository, then check again.' }}
                    </p>
                    <x-lifna::button variant="secondary" icon="lucide:refresh-cw" :href="route('sites.environments', $site->slug)">Check again</x-lifna::button>
                </div>
            @else
                <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}" class="space-y-4" data-add-preview>
                    @csrf
                    <div>
                        <h3 class="font-medium text-fg">Preview</h3>
                        <p class="mt-0.5 text-fg-muted">A temporary copy for one branch.</p>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="min-w-0">
                            <x-lifna::combobox id="new-preview-branch-picker" name="branch" label="Branch" placeholder="Choose a branch"
                                emptyLabel="No branch matches" :options="$previewBranches->map(fn(string $branch): array => ['value' => $branch, 'label' => $branch])->all()" :value="$previewBranches->contains(old('branch')) ? old('branch') : null" :error="$errors->get('branch')" />
                        </div>
                        <div class="min-w-0">
                            <x-lifna::label for="new-preview-source">Copy data from</x-lifna::label>
                            <x-lifna::select id="new-preview-source" name="source">
                                @foreach ($sourceOptions as $sourceEnv)
                                    <option value="{{ $sourceEnv->slug }}" @selected(old('source', $prodEnv?->slug) === $sourceEnv->slug)>{{ $overview->environmentLabel($sourceEnv) }}
                                    </option>
                                @endforeach
                            </x-lifna::select>
                            <x-field-error :messages="$errors->get('source')" class="text-xs" />
                        </div>
                    </div>
                    <div class="flex justify-end">
                        <x-lifna::button type="submit" icon="lucide:plus">Create preview</x-lifna::button>
                    </div>
                </form>
            @endif
        </div>
    </x-lifna::dialog>
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        // A refused branch, or a link to #add-environment, opens the form again.
        document.addEventListener('DOMContentLoaded', () => {
            const dialog = document.getElementById('add-environment');
            if ((dialog.dataset.openNow || window.location.hash === '#add-environment') && !dialog.open) dialog.showModal();
        });
    </script>
@endif
