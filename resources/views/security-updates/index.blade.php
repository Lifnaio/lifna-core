@php
    $latestActionable = $runs->first(fn($run) => in_array($run->status, ['packages_found', 'building', 'deploying', 'awaiting_approval'], true));
    $currentUpdatePolicy = ($site->update_policy ?? 'security') === 'rc' ? 'stable' : $site->update_policy ?? 'security';
    $policyLabels = [
        'security' => 'Security only',
        'stable' => 'Stable releases',
    ];
    $activeWorkflowStep = match ($latestActionable?->status) {
        'packages_found' => 1,
        'building', 'deploying' => 2,
        'awaiting_approval' => 3,
        default => null,
    };
    $workflowStatusLabel = $latestActionable
        ? match ($latestActionable->status) {
            'packages_found' => 'Updates found',
            'building', 'deploying' => 'Preparing review site',
            'awaiting_approval' => 'Ready for review',
            default => 'In progress',
        }
        : 'No review in progress';
    $workflowStatusCopy = $latestActionable
        ? match ($latestActionable->status) {
            'packages_found' => 'Choose the packages Lifna should test.',
            'building', 'deploying' => 'Lifna is applying updates away from production.',
            'awaiting_approval' => 'Open the test site before pushing to production.',
            default => 'Lifna is working through the update flow.',
        }
        : 'Run a check whenever you want a fresh update review.';
    $steps = [
        ['Check', 'Find Drupal core/module updates', 'lucide:scan-search'],
        ['Test', 'Create a disposable review site', 'lucide:flask-conical'],
        ['Review', 'Open the test site and verify it works', 'lucide:clipboard-check'],
        ['Push', 'Merge to main and deploy live', 'lucide:git-merge'],
    ];
    $sourceBranches = $environments->filter(fn($env) => filled($env->branch))->mapWithKeys(fn($env) => [$env->branch => "{$env->name} ({$env->branch})"]);
    $sourceBranches[$site->git_default_branch] ??= "{$site->git_default_branch} (default)";
@endphp

@if (request()->boolean('modal'))
    <div class="space-y-5">
        <div class="rounded-2xl border border-purple-100 bg-purple-50/70 p-5">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <div class="flex items-center gap-3">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-2xl bg-white text-purple-700 shadow-sm">
                            <iconify-icon icon="lucide:shield-check" class="text-xl"></iconify-icon>
                        </div>
                        <div>
                            <p class="text-sm font-semibold text-slate-900">Safe Drupal update workflow</p>
                            <p class="text-xs font-medium text-purple-700">Production waits for approval</p>
                        </div>
                    </div>
                    <p class="mt-4 text-sm leading-6 text-slate-600">
                        Lifna checks Composer packages, prepares a disposable review site, then waits for you before pushing updates to
                        <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs">{{ $site->git_default_branch }}</code>.
                    </p>
                </div>
                <form method="POST" action="{{ route('security-updates.check', $site->slug) }}">
                    @csrf
                    <x-button size="sm" icon="lucide:scan-search">Check now</x-button>
                </form>
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($steps as $i => [$label, $copy, $icon])
                @php
                    $stepNumber = $i + 1;
                    $isActiveStep = $activeWorkflowStep === $stepNumber;
                    $isCompleteStep = $activeWorkflowStep !== null && $stepNumber < $activeWorkflowStep;
                    $stepCardClass = $isActiveStep
                        ? 'border-purple-300 bg-purple-50 shadow-sm shadow-purple-100/70'
                        : ($isCompleteStep
                            ? 'border-emerald-200 bg-emerald-50/70'
                            : 'border-slate-200 bg-white');
                    $stepCircleClass = $isCompleteStep
                        ? 'bg-emerald-600 text-white'
                        : ($isActiveStep
                            ? 'bg-purple-700 text-white'
                            : 'bg-slate-100 text-slate-500');
                @endphp
                <div class="rounded-xl border p-4 {{ $stepCardClass }}">
                    <div class="flex items-start justify-between gap-3">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-bold {{ $stepCircleClass }}">
                            @if ($isCompleteStep)
                                <iconify-icon icon="lucide:check" class="text-base"></iconify-icon>
                            @else
                                {{ $stepNumber }}
                            @endif
                        </span>
                        <iconify-icon icon="{{ $icon }}" class="text-lg {{ $isActiveStep ? 'text-purple-700' : 'text-slate-400' }}"></iconify-icon>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <p class="text-sm font-semibold text-slate-900">{{ $label }}</p>
                        @if ($isActiveStep)
                            <span class="rounded-full bg-purple-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-purple-700">Now</span>
                        @endif
                    </div>
                    <p class="mt-1 text-xs leading-5 text-slate-500">{{ $copy }}</p>
                </div>
            @endforeach
        </div>

        <x-card title="Update status" :subtitle="$workflowStatusCopy">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-start gap-3">
                    <span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-full {{ $latestActionable ? 'bg-purple-700' : 'bg-slate-300' }}"></span>
                    <div>
                        <p class="text-sm font-semibold text-slate-900">{{ $workflowStatusLabel }}</p>
                        <p class="mt-1 text-sm text-slate-500">
                            {{ $runs->total() }} update check{{ $runs->total() === 1 ? '' : 's' }} recorded for this site.
                        </p>
                    </div>
                </div>
                <x-button variant="secondary" size="sm" :href="route('security-updates.index', $site->slug)" iconRight="lucide:external-link">Open full page</x-button>
            </div>
        </x-card>

        <x-card title="Current settings" subtitle="Controls how update reviews are opened.">
            <dl class="grid gap-4 text-sm sm:grid-cols-3">
                <div>
                    <dt class="font-medium text-slate-900">Weekly checks</dt>
                    <dd class="mt-1 text-slate-500">{{ $site->auto_security_updates ? 'On' : 'Paused' }}</dd>
                </div>
                <div>
                    <dt class="font-medium text-slate-900">Policy</dt>
                    <dd class="mt-1 text-slate-500">{{ $policyLabels[$currentUpdatePolicy] ?? 'Security only' }}</dd>
                </div>
                <div>
                    <dt class="font-medium text-slate-900">Production branch</dt>
                    <dd class="mt-1">
                        <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $site->git_default_branch }}</code>
                    </dd>
                </div>
            </dl>
        </x-card>
    </div>
@else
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

        <div class="space-y-6">
            <x-card class="border-purple-100" padding="p-0">
                <div class="grid overflow-hidden lg:grid-cols-[280px_minmax(0,1fr)]">
                    <div class="border-b border-purple-100 bg-purple-50/80 p-5 sm:p-6 lg:border-b-0 lg:border-r">
                        <div class="flex items-center gap-3">
                            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-white text-purple-700 shadow-sm">
                                <iconify-icon icon="lucide:shield-check" class="text-xl"></iconify-icon>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900">Safe Drupal update workflow</p>
                                <p class="text-xs font-medium text-purple-700">Production waits for approval</p>
                            </div>
                        </div>
                        <p class="mt-4 text-sm leading-6 text-slate-600">Lifna prepares updates away from production. You review the test site, then approve
                            the merge into <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs">{{ $site->git_default_branch }}</code>.</p>
                        <div class="mt-5 rounded-xl border border-purple-100 bg-white px-3 py-3">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Current status</p>
                            <div class="mt-1 flex items-start gap-2">
                                <span class="mt-1 h-2 w-2 shrink-0 rounded-full {{ $latestActionable ? 'bg-purple-700' : 'bg-slate-300' }}"></span>
                                <div>
                                    <p class="text-sm font-semibold text-slate-900">{{ $workflowStatusLabel }}</p>
                                    <p class="text-xs leading-5 text-slate-500">{{ $workflowStatusCopy }}</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="p-4 sm:p-6">
                        <div class="grid gap-3 md:grid-cols-2 2xl:grid-cols-4">
                            @foreach ($steps as $i => [$label, $copy, $icon])
                                @php
                                    $stepNumber = $i + 1;
                                    $isActiveStep = $activeWorkflowStep === $stepNumber;
                                    $isCompleteStep = $activeWorkflowStep !== null && $stepNumber < $activeWorkflowStep;
                                    $stepCardClass = $isActiveStep
                                        ? 'border-purple-300 bg-purple-50 shadow-sm shadow-purple-100/70'
                                        : ($isCompleteStep
                                            ? 'border-emerald-200 bg-emerald-50/70'
                                            : 'border-slate-200 bg-white');
                                    $stepCircleClass = $isCompleteStep
                                        ? 'bg-emerald-600 text-white'
                                        : ($isActiveStep
                                            ? 'bg-purple-700 text-white'
                                            : 'bg-slate-100 text-slate-500');
                                @endphp
                                <div class="rounded-xl border p-4 {{ $stepCardClass }}">
                                    <div class="flex items-start justify-between gap-3">
                                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-bold {{ $stepCircleClass }}">
                                            @if ($isCompleteStep)
                                                <iconify-icon icon="lucide:check" class="text-base"></iconify-icon>
                                            @else
                                                {{ $stepNumber }}
                                            @endif
                                        </span>
                                        <iconify-icon icon="{{ $icon }}"
                                            class="text-lg {{ $isActiveStep ? 'text-purple-700' : 'text-slate-400' }}"></iconify-icon>
                                    </div>
                                    <div class="mt-4 flex flex-wrap items-center gap-2">
                                        <p class="text-sm font-semibold text-slate-900">{{ $label }}</p>
                                        @if ($isActiveStep)
                                            <span
                                                class="rounded-full bg-purple-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-purple-700">Now</span>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-xs leading-5 text-slate-500">{{ $copy }}</p>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </x-card>

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr),340px]">
                <div class="min-w-0 space-y-5">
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
                                                            <span
                                                                class="text-[10px] font-bold uppercase tracking-wider text-slate-500">{{ ucfirst($type) }}</span>
                                                        </div>
                                                        @foreach ($packages as $pkg)
                                                            <label class="flex cursor-pointer items-center gap-3 px-5 py-3 hover:bg-slate-50">
                                                                <input type="checkbox" name="packages[]" value="{{ $pkg->id }}"
                                                                    @checked($pkg->selected)
                                                                    class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                                <div class="min-w-0 flex-1">
                                                                    <div class="flex flex-wrap items-center gap-2">
                                                                        <code
                                                                            class="truncate font-mono text-sm text-slate-900">{{ $pkg->package_name }}</code>
                                                                        @if ($pkg->is_security_update)
                                                                            <x-badge tone="danger">Security</x-badge>
                                                                        @endif
                                                                        @if ($pkg->advisory_url)
                                                                            <a href="{{ $pkg->advisory_url }}" target="_blank" rel="noopener"
                                                                                class="relative z-10 text-xs text-purple-700 hover:underline">Advisory</a>
                                                                        @endif
                                                                    </div>
                                                                </div>
                                                                <span
                                                                    class="shrink-0 whitespace-nowrap font-mono text-xs text-slate-500">{{ $pkg->current_version }}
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
                                                        @foreach ($sourceBranches as $branch => $label)
                                                            <option value="{{ $branch }}" @selected($branch === $site->git_default_branch)>
                                                                {{ $label }}
                                                            </option>
                                                        @endforeach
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
                                                    <p class="mt-1 text-sm text-slate-500">Open the test site, check the Drupal admin and key pages, then push
                                                        to
                                                        <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs">{{ $site->git_default_branch }}</code>.
                                                    </p>
                                                </div>
                                                <div class="flex flex-wrap gap-2">
                                                    @if ($run->updateEnvironment)
                                                        <x-button variant="secondary" size="sm" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $run->updateEnvironment->slug])"
                                                            target="_blank" rel="noopener">Open test site</x-button>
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
                                            <div class="flex shrink-0 items-center gap-2">
                                                @if ($run->status === 'failed' && $run->packages->where('selected', true)->isNotEmpty())
                                                    <form method="POST" action="{{ route('security-updates.retry', [$site->slug, $run->id]) }}">
                                                        @csrf
                                                        <x-button variant="secondary" size="sm" icon="lucide:rotate-cw">Retry</x-button>
                                                    </form>
                                                @endif
                                                <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])" iconRight="lucide:arrow-right">View</x-button>
                                            </div>
                                        </div>
                                    </x-card>
                                @endif
                            @endforeach
                        </div>
                        <div class="mt-4">{{ $runs->links() }}</div>
                    @endif
                </div>

                <aside class="space-y-5 xl:sticky xl:top-6 xl:self-start">
                    <x-card title="Current settings" subtitle="Controls how update reviews are opened.">
                        <dl class="space-y-4 text-sm">
                            <div class="flex items-start gap-3">
                                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500">
                                    <iconify-icon icon="{{ $site->auto_security_updates ? 'lucide:calendar-check' : 'lucide:calendar-x' }}"
                                        class="text-base"></iconify-icon>
                                </div>
                                <div>
                                    <dt class="font-medium text-slate-900">Weekly checks</dt>
                                    <dd class="text-slate-500">{{ $site->auto_security_updates ? 'On' : 'Paused' }}</dd>
                                </div>
                            </div>
                            <div class="flex items-start gap-3">
                                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500">
                                    <iconify-icon icon="lucide:sliders-horizontal" class="text-base"></iconify-icon>
                                </div>
                                <div>
                                    <dt class="font-medium text-slate-900">Policy</dt>
                                    <dd class="text-slate-500">{{ $policyLabels[$currentUpdatePolicy] ?? 'Security only' }}</dd>
                                </div>
                            </div>
                            <div class="flex items-start gap-3">
                                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500">
                                    <iconify-icon icon="lucide:git-branch" class="text-base"></iconify-icon>
                                </div>
                                <div>
                                    <dt class="font-medium text-slate-900">Production branch</dt>
                                    <dd><code
                                            class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $site->git_default_branch }}</code>
                                    </dd>
                                </div>
                            </div>
                        </dl>
                    </x-card>

                    <x-card title="Update settings" subtitle="Tune how broad each check should be.">
                        <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" class="space-y-5">
                            @csrf
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-3">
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
                                    @foreach ([['security', 'Security only', 'Known CVEs or Drupal security advisories. Lowest risk.', 'danger', 'Recommended'], ['stable', 'Stable releases', 'Security fixes plus stable patch and minor updates.', null, null]] as [$value, $label, $desc, $badgeTone, $badgeLabel])
                                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 px-3 py-3 hover:bg-slate-50">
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
                </aside>
            </div>
        </div>
    </x-app-layout>
@endif
