@php
    $latestActionable = $runs->first(fn($run) => in_array($run->status, ['packages_found', 'building', 'deploying', 'awaiting_approval'], true));
    $currentUpdatePolicy = ($site->update_policy ?? 'security') === 'rc' ? 'stable' : $site->update_policy ?? 'security';
    $steps = [
        ['Check', 'Find Drupal core/module updates'],
        ['Test', 'Create a disposable review site'],
        ['Review', 'Open the test site and verify it works'],
        ['Push', 'Merge to main and deploy live'],
    ];
@endphp

<x-app-layout title="Drupal Updates" :currentSite="$site">
    <x-page-header title="Drupal updates" icon="lucide:shield-check"
        subtitle="Review Drupal package updates safely: build a test site first, then push the proven branch to main." :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Drupal updates']]">
        <x-slot:actions>
            <form method="POST" action="{{ route('security-updates.check', $site->slug) }}">
                @csrf
                <x-button icon="lucide:scan-search">Check now</x-button>
            </form>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 xl:grid-cols-[1fr,340px] gap-6">
        <div class="space-y-5 min-w-0">
            <x-card class="bg-purple-50 border-purple-200" padding="p-5">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <p class="text-sm font-semibold text-slate-900">Safe Drupal update workflow</p>
                        <p class="mt-1 text-sm text-slate-600">Lifna prepares updates away from production. You review the test site, then approve the
                            merge into <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs">{{ $site->git_default_branch }}</code>.</p>
                    </div>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:min-w-[520px]">
                        @foreach ($steps as $i => [$label, $copy])
                            <div class="rounded-xl border border-purple-100 bg-white/80 p-3">
                                <div class="flex items-center gap-2">
                                    <span
                                        class="flex h-6 w-6 items-center justify-center rounded-full bg-purple-700 text-xs font-bold text-white">{{ $i + 1 }}</span>
                                    <span class="text-sm font-semibold text-slate-900">{{ $label }}</span>
                                </div>
                                <p class="mt-1 text-xs leading-5 text-slate-500">{{ $copy }}</p>
                            </div>
                        @endforeach
                    </div>
                </div>
            </x-card>

            @if ($runs->isEmpty())
                <x-card>
                    <x-empty-state icon="lucide:shield-check" title="No Drupal update checks yet"
                        description="Run a check now. When updates are found, Lifna can create a test site for review before anything touches production." />
                </x-card>
            @else
                <div class="space-y-4">
                    @foreach ($runs as $run)
                        @php
                            $isSelecting = $run->isAwaitingSelection();
                            $isPending = $run->isPendingApproval();
                            $isPreparing = in_array($run->status, ['building', 'deploying'], true);
                            $isNoUpdate = $run->status === 'no_updates';
                            $selectedPkgs = $run->packages->where('selected', true);
                            $displayPkgs = $selectedPkgs->isNotEmpty() ? $selectedPkgs : $run->packages;
                            $securityCount = $displayPkgs->where('is_security_update', true)->count();
                            $tone = match ($run->status) {
                                'packages_found' => 'info',
                                'building', 'deploying' => 'info',
                                'awaiting_approval' => 'warning',
                                'merged' => 'success',
                                'rejected', 'failed' => 'danger',
                                'no_updates' => 'neutral',
                                default => 'neutral',
                            };
                        @endphp

                        @if ($isNoUpdate)
                            <div class="flex items-center gap-2 rounded-xl border border-slate-100 bg-slate-50 px-4 py-3 text-sm text-slate-500">
                                <iconify-icon icon="lucide:check-circle" class="text-emerald-600"></iconify-icon>
                                <span>No updates found</span>
                                <span class="text-slate-300">·</span>
                                <span>{{ $run->created_at->format('d M Y H:i') }}</span>
                            </div>
                        @elseif($isSelecting)
                            <x-card padding="p-0" class="border-purple-200">
                                <div class="border-b border-slate-100 px-5 py-5">
                                    <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <x-badge tone="info" icon="lucide:list-checks">Step 1</x-badge>
                                                <h2 class="text-base font-semibold text-slate-900">Choose updates to test</h2>
                                            </div>
                                            <p class="mt-1 text-sm text-slate-500">{{ $run->packages->count() }}
                                                package{{ $run->packages->count() === 1 ? '' : 's' }}
                                                found. Select the Drupal packages Lifna should apply to a disposable test site.</p>
                                        </div>
                                        @if ($securityCount > 0)
                                            <x-badge tone="danger" icon="lucide:shield-alert">{{ $securityCount }} security</x-badge>
                                        @endif
                                    </div>
                                </div>

                                <form method="POST" action="{{ route('security-updates.apply', [$site->slug, $run->id]) }}">
                                    @csrf
                                    <div class="divide-y divide-slate-100">
                                        @foreach ($displayPkgs->groupBy('package_type') as $type => $packages)
                                            <div>
                                                <div class="bg-slate-50 px-5 py-2">
                                                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500">{{ ucfirst($type) }}</span>
                                                </div>
                                                @foreach ($packages as $pkg)
                                                    <label class="flex cursor-pointer items-center gap-3 px-5 py-3 hover:bg-slate-50">
                                                        <input type="checkbox" name="packages[]" value="{{ $pkg->id }}" @checked($pkg->selected)
                                                            class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                        <div class="min-w-0 flex-1">
                                                            <div class="flex flex-wrap items-center gap-2">
                                                                <code class="truncate font-mono text-sm text-slate-900">{{ $pkg->package_name }}</code>
                                                                @if ($pkg->is_security_update)
                                                                    <x-badge tone="danger">Security</x-badge>
                                                                @endif
                                                                @if ($pkg->advisory_url)
                                                                    <a href="{{ $pkg->advisory_url }}" target="_blank" rel="noopener"
                                                                        class="relative z-10 text-xs text-purple-700 hover:underline">Advisory</a>
                                                                @endif
                                                            </div>
                                                        </div>
                                                        <span class="shrink-0 whitespace-nowrap font-mono text-xs text-slate-500">{{ $pkg->current_version }}
                                                            <span class="mx-1 text-slate-300">→</span>
                                                            <span class="font-semibold text-emerald-700">{{ $pkg->new_version }}</span></span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        @endforeach
                                    </div>

                                    <div class="flex flex-col gap-3 border-t border-slate-100 bg-slate-50 px-5 py-4 md:flex-row md:items-end">
                                        <div class="flex-1">
                                            <label class="mb-1 block text-xs font-medium text-slate-700">Base branch</label>
                                            <select name="source_branch"
                                                class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                                @foreach ($environments as $env)
                                                    <option value="{{ $env->branch }}" @selected($env->branch === $site->git_default_branch)>
                                                        {{ $env->name }} ({{ $env->branch }})
                                                    </option>
                                                @endforeach
                                                <option value="{{ $site->git_default_branch }}">{{ $site->git_default_branch }} (default)</option>
                                            </select>
                                        </div>
                                        <x-button icon="lucide:flask-conical">Create test site</x-button>
                                        <x-button variant="ghost" :href="route('security-updates.show', [$site->slug, $run->id])">Details</x-button>
                                    </div>
                                </form>
                            </x-card>
                        @elseif($isPreparing)
                            <x-card tone="info">
                                <div class="flex items-start gap-3">
                                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-purple-100 text-purple-700">
                                        <iconify-icon icon="lucide:loader-2" class="animate-spin text-xl"></iconify-icon>
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h2 class="text-base font-semibold text-slate-900">Preparing test site</h2>
                                            <x-badge tone="info">{{ ucfirst($run->status) }}</x-badge>
                                        </div>
                                        <p class="mt-1 text-sm text-slate-500">Lifna is building an isolated Drupal environment from
                                            <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">{{ $run->source_branch }}</code>.
                                        </p>
                                    </div>
                                </div>
                            </x-card>
                        @elseif($isPending)
                            <x-card padding="p-0" tone="warning">
                                <div class="border-b border-amber-100 px-5 py-5">
                                    <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <x-badge tone="warning" icon="lucide:flask-conical">Review test site</x-badge>
                                                <h2 class="text-base font-semibold text-slate-900">{{ $selectedPkgs->count() }}
                                                    package{{ $selectedPkgs->count() === 1 ? '' : 's' }} ready for review</h2>
                                            </div>
                                            <p class="mt-1 text-sm text-slate-500">Open the test site, check the Drupal admin and key pages, then push to
                                                <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs">{{ $site->git_default_branch }}</code>.
                                            </p>
                                        </div>
                                        <div class="flex flex-wrap gap-2">
                                            @if ($run->updateEnvironment)
                                                <x-button variant="secondary" size="sm" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $run->updateEnvironment->slug])" target="_blank"
                                                    rel="noopener">Open test site</x-button>
                                            @endif
                                            <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])">Details</x-button>
                                        </div>
                                    </div>
                                </div>

                                <div class="space-y-2 px-5 py-4">
                                    @foreach ($selectedPkgs as $pkg)
                                        <div class="flex items-center justify-between gap-3 rounded-xl bg-white px-3 py-2 text-xs">
                                            <div class="flex min-w-0 items-center gap-2">
                                                <iconify-icon icon="{{ $pkg->is_security_update ? 'lucide:shield-alert' : 'lucide:package' }}"
                                                    class="{{ $pkg->is_security_update ? 'text-red-500' : 'text-slate-400' }} shrink-0"></iconify-icon>
                                                <code class="truncate font-mono text-slate-900">{{ $pkg->package_name }}</code>
                                            </div>
                                            <span class="shrink-0 font-mono text-slate-500">{{ $pkg->current_version }} <span
                                                    class="mx-1 text-slate-300">→</span>
                                                <span class="font-semibold text-emerald-700">{{ $pkg->new_version }}</span></span>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="flex flex-col gap-2 border-t border-amber-100 bg-amber-50/60 px-5 py-4 sm:flex-row">
                                    <form method="POST" action="{{ route('security-updates.approve', [$site->slug, $run->id]) }}">
                                        @csrf
                                        <x-button icon="lucide:git-merge">Push to main</x-button>
                                    </form>
                                    <form method="POST" action="{{ route('security-updates.reject', [$site->slug, $run->id]) }}">
                                        @csrf
                                        <x-button variant="secondary" icon="lucide:x">Reject</x-button>
                                    </form>
                                </div>
                            </x-card>
                        @else
                            <x-card>
                                <div class="flex items-start justify-between gap-4">
                                    <div class="min-w-0 flex-1">
                                        <div class="mb-2 flex flex-wrap items-center gap-2">
                                            <x-badge :tone="$tone">{{ ucfirst(str_replace('_', ' ', $run->status)) }}</x-badge>
                                            <span class="text-sm font-medium text-slate-700">{{ $displayPkgs->count() }}
                                                package{{ $displayPkgs->count() === 1 ? '' : 's' }}</span>
                                            <span class="text-xs text-slate-400">{{ $run->created_at->format('d M Y') }}</span>
                                        </div>
                                        <div class="flex flex-wrap gap-1">
                                            @foreach ($displayPkgs as $pkg)
                                                <span
                                                    class="inline-flex items-center gap-1 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-600">
                                                    {{ $pkg->package_name }}
                                                    <span class="text-slate-400">{{ $pkg->current_version }} → {{ $pkg->new_version }}</span>
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                    <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])" iconRight="lucide:arrow-right">View</x-button>
                                </div>
                            </x-card>
                        @endif
                    @endforeach
                </div>
                <div class="mt-4">{{ $runs->links() }}</div>
            @endif
        </div>

        <aside class="space-y-5">
            <x-card title="How this works" subtitle="The live site is not changed until you approve.">
                <ol class="space-y-3 text-sm text-slate-600">
                    <li class="flex gap-3"><span
                            class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-bold text-purple-700">1</span><span>Select
                            Drupal packages to update.</span></li>
                    <li class="flex gap-3"><span
                            class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-bold text-purple-700">2</span><span>Lifna
                            creates a test site from the selected branch.</span></li>
                    <li class="flex gap-3"><span
                            class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-bold text-purple-700">3</span><span>You
                            review the result in Drupal.</span></li>
                    <li class="flex gap-3"><span
                            class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-bold text-purple-700">4</span><span>Approval
                            merges the update branch into main and deploys production.</span></li>
                </ol>
            </x-card>

            <details class="group">
                <summary class="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-slate-500 hover:text-slate-700">
                    <iconify-icon icon="lucide:settings-2" class="text-base"></iconify-icon>
                    Update settings
                    <iconify-icon icon="lucide:chevron-down" class="text-xs transition-transform group-open:rotate-180"></iconify-icon>
                </summary>
                <x-card class="mt-3">
                    <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" class="space-y-5">
                        @csrf
                        <label class="flex cursor-pointer items-start gap-3">
                            <input type="checkbox" name="auto_security_updates" value="1" @checked($site->auto_security_updates)
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <div>
                                <div class="text-sm font-medium text-slate-900">Automatic weekly checks</div>
                                <div class="text-xs text-slate-500">Lifna checks Composer packages weekly and opens a review when updates are found.</div>
                            </div>
                        </label>

                        <div>
                            <p class="mb-2 text-sm font-medium text-slate-900">Update policy</p>
                            <div class="space-y-2">
                                @foreach ([['security', 'Security only', 'Known CVEs or Drupal security advisories. Lowest risk.', 'danger', 'Recommended'], ['stable', 'Stable releases', 'Security fixes plus stable patch and minor updates.', null, null], ['major', 'Major updates', 'Include major version upgrades. Higher risk; test carefully before approval.', 'warning', 'Opt-in']] as [$value, $label, $desc, $badgeTone, $badgeLabel])
                                    <label class="flex cursor-pointer items-start gap-3">
                                        <input type="radio" name="update_policy" value="{{ $value }}" @checked($currentUpdatePolicy === $value)
                                            class="mt-0.5 border-slate-300 text-purple-700 focus:ring-purple-700">
                                        <div>
                                            <div class="flex items-center gap-1.5 text-sm font-medium text-slate-900">
                                                {{ $label }}
                                                @if ($badgeLabel)
                                                    <x-badge :tone="$badgeTone">{{ $badgeLabel }}</x-badge>
                                                @endif
                                            </div>
                                            <div class="text-xs text-slate-500">{{ $desc }}</div>
                                        </div>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <x-button size="sm">Save settings</x-button>
                    </form>
                </x-card>
            </details>
        </aside>
    </div>
</x-app-layout>
