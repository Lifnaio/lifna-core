@if ($envs->isEmpty())
    <x-card>
        <x-empty-state icon="lucide:git-branch" title="No environments yet" description="Provisioning will create your production environment automatically." />
    </x-card>
@else
    @php
        $customerTestEnvs = collect([$devEnv])
            ->filter()
            ->merge($previews);
        $allNonProd = $customerTestEnvs->merge($pilotUpdateEnvs);
        $nonProdMax = $previewMax;
        $canAddEnv = $site->canAddTestEnvironment();
        $envIds = $envs->pluck('id');
        $childrenByParentId = $allNonProd->groupBy(function ($env) use ($prodEnv, $envIds) {
            if ($env->source_environment_id && $envIds->contains($env->source_environment_id)) {
                return $env->source_environment_id;
            }

            return $prodEnv?->id ?? 0;
        });
        $treeRoots = $prodEnv ? collect([$prodEnv]) : $childrenByParentId->get(0) ?? collect();
        $showCreateFirstTest = $allNonProd->isEmpty() && !($site->git_provider === 'github' && $inactiveBranches->isNotEmpty());
        $sourceOptions = $envs
            ->whereIn('type', ['production', 'development', 'preview'])
            ->sortBy(fn($env) => sprintf('%02d-%s', ['production' => 0, 'development' => 1, 'preview' => 2][$env->type] ?? 9, $env->name))
            ->values();
    @endphp
    <x-card title="Environment tree" subtitle="Production is the root. Test and preview environments branch from their parent.">
        <x-slot:actions>
            <span class="text-xs text-fg-muted tabular-nums">{{ $customerTestEnvs->count() }}/{{ $nonProdMax }} test slots</span>
        </x-slot:actions>

        <div class="space-y-3">
            @foreach ($treeRoots as $rootEnv)
                @include('sites._env_tree_node', [
                    'env' => $rootEnv,
                    'site' => $site,
                    'childrenByParentId' => $childrenByParentId,
                    'depth' => 0,
                    'visited' => [],
                    'isLast' => $loop->last,
                    'inactiveBranches' => $inactiveBranches,
                    'canAddEnv' => $canAddEnv,
                    'devEnv' => $devEnv,
                    'sourceOptions' => $sourceOptions,
                ])
            @endforeach

            @if ($showCreateFirstTest)
                <div class="relative pl-7">
                    <span class="absolute left-0 top-0 h-7 w-px bg-subtle-active"></span>
                    <span class="absolute left-0 top-7 h-px w-5 bg-subtle-active"></span>
                    <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                        @csrf
                        <div class="rounded-xl border border-dashed border-line-control bg-subtle px-4 py-4">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm font-semibold text-fg">Create a test branch from production</p>
                                    <p class="mt-1 text-xs text-fg-muted">Use develop or previews to verify changes before promoting them back to
                                        main.</p>
                                </div>
                                <x-button variant="primary" size="sm" icon="lucide:plus">Create environment</x-button>
                            </div>
                        </div>
                    </form>
                </div>
            @endif
        </div>

        @if ($allNonProd->isNotEmpty())
            @if ($canAddEnv)
                <details class="mt-4 border-t border-line pt-4 group">
                    <summary
                        class="cursor-pointer inline-flex items-center gap-1 px-3 py-2 text-sm text-accent-fg hover:text-accent-fg font-medium rounded-lg hover:bg-accent-soft focus:outline-none focus:ring-2 focus:ring-accent/30">
                        <iconify-icon icon="lucide:plus-circle"></iconify-icon>
                        Add environment
                    </summary>
                    @if (!$devEnv)
                        {{-- No staging yet — create the develop env --}}
                        <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}" class="mt-3">
                            @csrf
                            <x-button variant="primary" size="sm" icon="lucide:flask-conical">Create staging environment</x-button>
                        </form>
                    @else
                        {{-- Staging exists — create a preview from a branch --}}
                        <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}" class="mt-3 space-y-2">
                            @csrf
                            <div class="grid sm:grid-cols-2 gap-2">
                                <label class="block">
                                    <span class="sr-only">Branch</span>
                                    <input type="text" name="branch" placeholder="feature/my-branch" required list="lifna-branches-{{ $site->slug }}"
                                        class="rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm w-full">
                                </label>
                                @if (!empty($branches))
                                    <datalist id="lifna-branches-{{ $site->slug }}">
                                        @foreach ($branches as $branch)
                                            <option value="{{ $branch }}"></option>
                                        @endforeach
                                    </datalist>
                                @endif
                                <label class="block">
                                    <span class="sr-only">Source environment</span>
                                    <select name="source"
                                        class="rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm w-full">
                                        @foreach ($sourceOptions as $sourceEnv)
                                            <option value="{{ $sourceEnv->slug }}">from {{ $sourceEnv->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            </div>
                            <x-button variant="primary" size="sm">Add</x-button>
                        </form>
                    @endif
                </details>
            @else
                <p class="mt-4 pt-4 border-t border-line text-xs text-fg-muted">
                    <iconify-icon icon="lucide:info" class="text-sm align-text-bottom"></iconify-icon>
                    Limit reached ({{ $nonProdMax }}). Delete an environment to free a slot.
                </p>
            @endif
        @endif
    </x-card>
@endif
