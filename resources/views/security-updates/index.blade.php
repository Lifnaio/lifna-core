<x-app-layout title="Site Updates" :currentSite="$site">
    <x-page-header title="Site updates" icon="lucide:refresh-cw" subtitle="Automatic weekly Composer checks. Review pending updates and approve to deploy."
        :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Site updates']]" />

    @if ($runs->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:refresh-cw" title="No update runs yet"
                description="Lifna checks weekly automatically. New runs appear here when packages have updates available." />
        </x-card>
    @else
        <div class="space-y-3">
            @foreach ($runs as $run)
                @php
                    $isPending = $run->isPendingApproval();
                    $isSelecting = $run->isAwaitingSelection();
                    $isNoUpdate = $run->status === 'no_updates';
                    $tone = match ($run->status) {
                        'awaiting_approval' => 'warning',
                        'merged' => 'success',
                        'rejected', 'failed' => 'danger',
                        'packages_found' => 'info',
                        'no_updates' => 'neutral',
                        default => 'info',
                    };
                @endphp

                @if ($isNoUpdate)
                    {{-- Single compact line for no-update runs --}}
                    <div class="flex items-center gap-2 px-4 py-2 rounded-lg bg-slate-50 border border-slate-100 text-xs text-slate-400">
                        <iconify-icon icon="lucide:check-circle" class="flex-shrink-0"></iconify-icon>
                        <span>No updates found</span>
                        <span class="text-slate-300">·</span>
                        <span>{{ $run->created_at->format('d M Y') }}</span>
                    </div>
                @elseif($isSelecting)
                    {{-- Package selection card --}}
                    <x-card padding="p-0">
                        <div class="px-5 pt-5 pb-4 border-b border-slate-100">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    <p class="text-sm font-semibold text-slate-900">{{ $run->packages->count() }}
                                        update{{ $run->packages->count() === 1 ? '' : 's' }} available</p>
                                    <p class="text-xs text-slate-500 mt-0.5">Select which packages to update and choose a target branch.</p>
                                </div>
                                <x-badge tone="info">Review &amp; select</x-badge>
                            </div>
                        </div>

                        <form method="POST" action="{{ route('security-updates.apply', [$site->slug, $run->id]) }}">
                            @csrf

                            {{-- Package list with checkboxes --}}
                            <div class="divide-y divide-slate-50">
                                @php
                                    $grouped = $run->packages->groupBy('package_type');
                                    $typeOrder = ['core', 'module', 'theme', 'library'];
                                    $sortedGroups = collect($typeOrder)
                                        ->filter(fn($t) => $grouped->has($t))
                                        ->mapWithKeys(fn($t) => [$t => $grouped[$t]])
                                        ->merge($grouped->reject(fn($_, $k) => in_array($k, $typeOrder)));
                                @endphp
                                @foreach ($sortedGroups as $type => $packages)
                                    <div>
                                        <div class="px-5 py-2 bg-slate-50 border-y border-slate-100">
                                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500">{{ ucfirst($type) }}</span>
                                        </div>
                                        @foreach ($packages as $pkg)
                                            <label class="flex items-center gap-3 px-5 py-3 hover:bg-slate-50 cursor-pointer group">
                                                <input type="checkbox" name="packages[]" value="{{ $pkg->id }}" {{ $pkg->selected ? 'checked' : '' }}
                                                    class="rounded border-slate-300 text-purple-700 focus:ring-purple-700 flex-shrink-0">
                                                <div class="flex items-center gap-2 flex-1 min-w-0">
                                                    @if ($pkg->is_security_update)
                                                        <iconify-icon icon="lucide:shield-alert" class="text-red-500 flex-shrink-0 text-sm"></iconify-icon>
                                                    @else
                                                        <iconify-icon icon="lucide:package" class="text-slate-400 flex-shrink-0 text-sm"></iconify-icon>
                                                    @endif
                                                    <code class="text-sm font-mono text-slate-900 truncate">{{ $pkg->package_name }}</code>
                                                    @if ($pkg->is_security_update)
                                                        <x-badge tone="danger">Security</x-badge>
                                                    @endif
                                                    @if ($pkg->advisory_url)
                                                        <a href="{{ $pkg->advisory_url }}" target="_blank" rel="noopener"
                                                            class="text-xs text-purple-700 hover:underline flex-shrink-0">Advisory →</a>
                                                    @endif
                                                </div>
                                                <span class="font-mono text-xs text-slate-500 flex-shrink-0 whitespace-nowrap">
                                                    {{ $pkg->current_version }} <span class="text-slate-300 mx-1">→</span> <span
                                                        class="text-emerald-700 font-semibold">{{ $pkg->new_version }}</span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>

                            {{-- Footer: branch selector + apply --}}
                            <div class="px-5 py-4 bg-slate-50 border-t border-slate-100 flex flex-wrap items-end gap-3">
                                <div class="flex-1 min-w-48">
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Apply to branch</label>
                                    <select name="source_branch"
                                        class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                        @foreach ($environments as $env)
                                            <option value="{{ $env->branch }}" {{ $env->branch === $site->git_default_branch ? 'selected' : '' }}>
                                                {{ $env->name }} ({{ $env->branch }})
                                            </option>
                                        @endforeach
                                        <option value="{{ $site->git_default_branch }}">{{ $site->git_default_branch }} (default)</option>
                                    </select>
                                </div>
                                <x-button variant="primary" size="sm" icon="lucide:play">Apply selected updates</x-button>
                                <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])">View details</x-button>
                            </div>
                        </form>
                    </x-card>
                @elseif($isPending)
                    {{-- Awaiting approval --}}
                    <x-card padding="p-0" tone="warning">
                        <div class="px-5 pt-5 pb-4 border-b border-amber-100">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    @php $selectedPkgs = $run->packages->where('selected', true); @endphp
                                    <p class="text-sm font-semibold text-slate-900">{{ $selectedPkgs->count() }}
                                        package{{ $selectedPkgs->count() === 1 ? '' : 's' }} ready to deploy</p>
                                    <p class="text-xs text-slate-500 mt-0.5">
                                        Test environment verified · checked {{ $run->created_at->diffForHumans() }}
                                        @if ($run->source_branch)
                                            · based on <code class="bg-white px-1 rounded font-mono">{{ $run->source_branch }}</code>
                                        @endif
                                    </p>
                                </div>
                                <x-badge tone="warning">Awaiting approval</x-badge>
                            </div>
                            <div class="mt-3 flex gap-2 flex-wrap">
                                <form method="POST" action="{{ route('security-updates.approve', [$site->slug, $run->id]) }}">
                                    @csrf
                                    <x-button variant="primary" size="sm" icon="lucide:check">Approve &amp; deploy</x-button>
                                </form>
                                <form method="POST" action="{{ route('security-updates.reject', [$site->slug, $run->id]) }}">
                                    @csrf
                                    <x-button variant="secondary" size="sm" icon="lucide:x">Reject</x-button>
                                </form>
                                <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])" iconRight="lucide:arrow-right" class="ml-auto">Details</x-button>
                            </div>
                        </div>
                        <div class="px-5 py-3 space-y-1.5">
                            @foreach ($selectedPkgs as $pkg)
                                <div class="flex items-center justify-between gap-3 text-xs">
                                    <div class="flex items-center gap-2 min-w-0">
                                        @if ($pkg->is_security_update)
                                            <iconify-icon icon="lucide:shield-alert" class="text-red-500 flex-shrink-0"></iconify-icon>
                                        @else
                                            <iconify-icon icon="lucide:package" class="text-slate-400 flex-shrink-0"></iconify-icon>
                                        @endif
                                        <code class="font-mono text-slate-900 truncate">{{ $pkg->package_name }}</code>
                                        @if ($pkg->is_security_update)
                                            <x-badge tone="danger">Security</x-badge>
                                        @endif
                                    </div>
                                    <span class="font-mono text-slate-500 flex-shrink-0">{{ $pkg->current_version }} <span class="text-slate-300 mx-1">→</span>
                                        <span class="text-emerald-700 font-semibold">{{ $pkg->new_version }}</span></span>
                                </div>
                            @endforeach
                        </div>
                    </x-card>
                @else
                    {{-- Past run: compact --}}
                    <x-card>
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-2 flex-wrap mb-1.5">
                                    <x-badge :tone="$tone">{{ ucfirst(str_replace('_', ' ', $run->status)) }}</x-badge>
                                    <span class="text-sm font-medium text-slate-700">
                                        {{ $run->packages->where('selected', true)->count() ?: $run->packages->count() }}
                                        package{{ $run->packages->count() === 1 ? '' : 's' }}
                                    </span>
                                    <span class="text-xs text-slate-400">{{ $run->created_at->format('d M Y') }}</span>
                                </div>
                                @php $displayPkgs = $run->packages->where('selected', true)->whenEmpty(fn($c) => $run->packages); @endphp
                                @if ($displayPkgs->isNotEmpty())
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($displayPkgs as $pkg)
                                            <span
                                                class="inline-flex items-center gap-1 text-[11px] bg-slate-100 text-slate-600 px-1.5 py-0.5 rounded font-mono">
                                                {{ $pkg->package_name }}
                                                @if ($pkg->current_version && $pkg->new_version)
                                                    <span class="text-slate-400">{{ $pkg->current_version }} → {{ $pkg->new_version }}</span>
                                                @endif
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                            <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])" iconRight="lucide:arrow-right">View</x-button>
                        </div>
                    </x-card>
                @endif
            @endforeach
        </div>
        <div class="mt-4">{{ $runs->links() }}</div>
    @endif

    {{-- Settings: secondary, tucked at the bottom --}}
    <details class="mt-6 group">
        <summary class="cursor-pointer inline-flex items-center gap-2 text-sm text-slate-500 hover:text-slate-700 font-medium">
            <iconify-icon icon="lucide:settings-2" class="text-base"></iconify-icon>
            Update settings
            <iconify-icon icon="lucide:chevron-down" class="text-xs group-open:rotate-180 transition-transform"></iconify-icon>
        </summary>
        <x-card class="mt-3">
            <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" class="space-y-5">
                @csrf
                <label class="flex items-start gap-3 cursor-pointer">
                    <input type="checkbox" name="auto_security_updates" value="1" {{ $site->auto_security_updates ? 'checked' : '' }}
                        class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                    <div>
                        <div class="text-sm font-medium text-slate-900">Automatic weekly checks</div>
                        <div class="text-xs text-slate-500">Lifna runs a Composer audit every week and opens a review when updates are found.</div>
                    </div>
                </label>

                <div>
                    <p class="text-sm font-medium text-slate-900 mb-2">Update policy</p>
                    <div class="space-y-2">
                        @foreach ([['security', 'Security only', 'Packages with a known CVE or Drupal security advisory. Lowest risk.', 'danger', 'Recommended'], ['stable', 'Stable releases', 'Security fixes plus any stable (non-pre-release) package updates.', null, null], ['rc', 'Include pre-releases', 'Everything above plus release candidates, beta and alpha versions.', null, null]] as [$value, $label, $desc, $badgeTone, $badgeLabel])
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="update_policy" value="{{ $value }}"
                                    {{ ($site->update_policy ?? 'security') === $value ? 'checked' : '' }}
                                    class="mt-0.5 border-slate-300 text-purple-700 focus:ring-purple-700">
                                <div>
                                    <div class="text-sm font-medium text-slate-900 flex items-center gap-1.5">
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

                <x-button variant="primary" size="sm">Save settings</x-button>
            </form>
        </x-card>
    </details>
</x-app-layout>
