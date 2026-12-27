<x-app-layout title="Admin overview">
    <x-page-header title="Admin overview" subtitle="Everything across Lifna that needs a person today.">
        <x-slot:actions>
            <x-button variant="secondary" icon="lucide:user-plus" :href="route('admin.users', ['add' => 1])">Add account</x-button>
        </x-slot:actions>
    </x-page-header>

    @php
        $failedCount = $failedDeploys->count();
        $needs = [];
        if ($waitingTickets->isNotEmpty()) {
            $oldest = $waitingTickets->first();
            $needs[] = [
                'lucide:life-buoy',
                $waitingTickets->count() . ' support ' . Str::plural('conversation', $waitingTickets->count()) . ' waiting for Lifna',
                'Oldest: ' . $oldest->subject . ', ' . $oldest->created_at->diffForHumans(),
                'Open queue',
                route('admin.support.index'),
            ];
        }
        if ($failedCount > 0) {
            $needs[] = [
                'lucide:rocket',
                $failedCount . ' ' . Str::plural('deploy', $failedCount) . ' failed in the last 24 hours',
                $failedDeploys->map(fn($a) => trim(($a->site?->name ?? 'Deleted site') . ' ' . ($a->environment?->name ?? '')))->unique()->take(3)->join(', '),
                'View',
                '#failed-deploys',
            ];
        }
        if ($serverOrders->isNotEmpty()) {
            $order = $serverOrders->first();
            $needs[] = [
                'lucide:server',
                $serverOrders->count() . ' dedicated server ' . Str::plural('order', $serverOrders->count()) . ' waiting for approval',
                'Oldest: ' . $order->name . ', ordered ' . $order->created_at->diffForHumans(),
                'Open servers',
                route('admin.servers'),
            ];
        }
        if ($pendingDiscounts->isNotEmpty()) {
            $needs[] = [
                'lucide:badge-percent',
                $pendingDiscounts->count() . ' discount ' . Str::plural('application', $pendingDiscounts->count()) . ' to review',
                $pendingDiscounts->map(fn($a) => $a->agency?->name)->filter()->take(3)->join(', '),
                'Review',
                route('admin.discount-applications'),
            ];
        }
        if ($stats['failed_backups_24h'] > 0 || $stats['control_plane_backup_failed']) {
            $needs[] = [
                'lucide:archive-x',
                $stats['control_plane_backup_failed']
                    ? "Lifna's own database backup failed"
                    : $stats['failed_backups_24h'] . ' site ' . Str::plural('backup', $stats['failed_backups_24h']) . ' failed in the last 24 hours',
                'See the backups below',
                'View',
                '#backups',
            ];
        }
        $newThisWeek = $recentSites
            ->filter(fn($s) => $s->created_at->gte(now()->subWeek()))
            ->map(fn($s) => ['name' => $s->name, 'kind' => 'site', 'at' => $s->created_at])
            ->concat(
                $recentUsers
                    ->filter(fn($u) => $u->created_at->gte(now()->subWeek()))
                    ->map(fn($u) => ['name' => $u->email, 'kind' => 'account', 'at' => $u->created_at]),
            )
            ->sortByDesc('at')
            ->take(6);
        $perSite = $stats['active_sites'] . ' × £' . number_format(config('lifna.base_price_pence') / 100, 0);
        $plans = $stats['plans'];
        $sitesHint =
            $plans === null ? $stats['active_sites'] . ' paying' : ($stats['active_sites'] > 0 ? $stats['active_sites'] . ' on the per-site plan' : null);
        $monthlyHint =
            $plans === null
                ? $perSite
                : implode(
                    ', ',
                    array_filter([
                        $plans['plans'] . ' on a plan',
                        $plans['trials'] > 0 ? $plans['trials'] . ' in trial' : null,
                        $stats['active_sites'] > 0 ? $perSite . ' per site' : null,
                    ]),
                );
        $deploysHint = $failedCount === 0 ? 'none failed' : $failedCount . ' failed';
    @endphp

    <div class="space-y-6">
        <x-lifna::stats :items="[
            [
                'label' => 'Accounts',
                'value' => number_format($stats['total_users']),
                'hint' => $stats['total_agencies'] . ' ' . Str::plural('agency', $stats['total_agencies']),
            ],
            ['label' => 'Sites', 'value' => number_format($stats['total_sites']), 'hint' => $sitesHint],
            ['label' => 'Deploys, last 24 hours', 'value' => number_format($stats['recent_deploys']), 'hint' => $deploysHint],
            [
                'label' => $plans === null ? 'Projected monthly' : 'Plans, a month',
                'value' => '£' . number_format($stats['projected_mrr_pence'] / 100, 0),
                'hint' => $monthlyHint,
            ],
        ]" />

        <section aria-labelledby="needs-heading" data-admin-needs>
            <h2 id="needs-heading" class="mb-3 text-sm font-semibold text-fg">Needs you</h2>
            @if ($needs === [])
                <x-card>
                    <p class="flex items-center gap-2 text-sm text-fg-muted"><iconify-icon icon="lucide:circle-check" class="text-success-fg"
                            aria-hidden="true"></iconify-icon>Nothing needs a
                        person right now.</p>
                </x-card>
            @else
                <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm">
                    @foreach ($needs as [$icon, $title, $detail, $action, $href])
                        <li class="flex flex-wrap items-center gap-3 px-4 py-3">
                            <span class="grid size-8 shrink-0 place-items-center rounded-md bg-subtle text-fg-muted" aria-hidden="true"><iconify-icon
                                    icon="{{ $icon }}"></iconify-icon></span>
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-fg">{{ $title }}</p>
                                @if ($detail !== '')
                                    <p class="text-xs text-fg-muted">{{ $detail }}</p>
                                @endif
                            </div>
                            <x-button variant="secondary" size="sm" :href="$href">{{ $action }}</x-button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <div class="grid gap-6 lg:grid-cols-2">
            <section id="backups" aria-labelledby="backups-heading" class="min-w-0 scroll-mt-6">
                <h2 id="backups-heading" class="mb-3 text-sm font-semibold text-fg">Backups</h2>
                <x-card>
                    <dl class="space-y-2 text-sm">
                        <div class="flex flex-wrap justify-between gap-2">
                            <dt class="text-fg-muted">Lifna's own database</dt>
                            <dd>
                                @if ($hostBacksUpDatabase)
                                    <span class="text-xs text-fg-muted">Not taken by Lifna here, relies on the hosting provider's database backups</span>
                                @elseif ($controlPlaneBackup)
                                    <x-badge
                                        :tone="$controlPlaneBackup->status === 'complete' ? 'success' : 'danger'">{{ $controlPlaneBackup->status === 'complete' ? ($controlPlaneBackup->verified_at ? 'Complete, verified' : 'Complete, not verified') : ucfirst($controlPlaneBackup->status) }}</x-badge>
                                    <span class="text-xs text-fg-muted">{{ $controlPlaneBackup->created_at->diffForHumans() }}</span>
                                @else
                                    <x-badge tone="warning">No snapshot yet</x-badge>
                                @endif
                            </dd>
                            @if ($controlPlaneBackup?->status === 'failed' && $controlPlaneBackup->notes)
                                <dd class="w-full break-words text-xs text-fg-muted">{{ Str::limit($controlPlaneBackup->notes, 300) }}</dd>
                            @endif
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Failed site backups, 24 hours</dt>
                            <dd class="font-mono text-xs">{{ $stats['failed_backups_24h'] }}</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Complete but not verified</dt>
                            <dd class="font-mono text-xs">{{ $stats['unverified_backups'] }}</dd>
                        </div>
                    </dl>
                    @if ($recentBackups->isNotEmpty())
                        <details class="mt-4 border-t border-line pt-3 text-sm">
                            <summary class="cursor-pointer text-fg-muted hover:text-fg">Latest {{ $recentBackups->count() }} site backups</summary>
                            <ul class="mt-2 space-y-2">
                                @foreach ($recentBackups as $backup)
                                    <li class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="min-w-0">
                                            <span class="text-fg">{{ $backup->site?->name }} / {{ $backup->environment?->name }}</span>
                                            <span class="block text-xs text-fg-muted">{{ ucfirst($backup->retention_tier) }} ·
                                                {{ $backup->verified_at ? 'integrity verified' : 'not verified' }} ·
                                                {{ $backup->created_at->diffForHumans() }}</span>
                                            @if ($backup->status === 'failed' && $backup->failure_reason)
                                                <span class="block break-words text-xs text-fg-muted">{{ $backup->failure_reason }}</span>
                                            @endif
                                        </span>
                                        <x-badge :tone="$backup->status === 'complete' && $backup->offsite_status === 'complete' ? 'success' : 'danger'">{{ $backup->status === 'complete' ? $backup->offsite_status : $backup->status }}</x-badge>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </x-card>
            </section>

            <section aria-labelledby="new-heading" class="min-w-0">
                <h2 id="new-heading" class="mb-3 text-sm font-semibold text-fg">New this week</h2>
                <x-card>
                    @if ($newThisWeek->isEmpty())
                        <p class="text-sm text-fg-muted">No new sites or accounts this week.</p>
                    @else
                        <ul class="space-y-2 text-sm">
                            @foreach ($newThisWeek as $new)
                                <li class="flex justify-between gap-2">
                                    <span class="min-w-0 truncate"><span class="font-medium text-fg">{{ $new['name'] }}</span> <span
                                            class="text-fg-muted">{{ $new['kind'] }}</span></span>
                                    <span class="shrink-0 text-xs text-fg-muted">{{ $new['at']->diffForHumans() }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
            </section>
        </div>

        <section id="failed-deploys" aria-labelledby="failed-heading" class="scroll-mt-6">
            <h2 id="failed-heading" class="mb-3 text-sm font-semibold text-fg">Failed deploys, last 24 hours</h2>
            @if ($failedDeploys->isEmpty())
                <x-card>
                    <p class="text-sm text-fg-muted">No failed deploys in the last 24 hours.</p>
                </x-card>
            @else
                <x-lifna::table caption="Failed deploys in the last 24 hours">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Site</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Environment</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">What happened</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($failedDeploys as $action)
                            <tr @class(['relative', 'hover:bg-subtle' => $action->site])>
                                <td data-primary class="px-4 py-3">
                                    @if ($action->site)
                                        <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
                                            class="font-medium text-fg after:absolute after:inset-0">{{ $action->site->name }}</a>
                                    @else
                                        <span class="font-medium text-fg">Deleted site</span>
                                    @endif
                                </td>
                                <td data-label="Environment" class="px-4 py-3">{{ $action->environment?->name ?? 'None' }}</td>
                                <td data-label="What happened" class="px-4 py-3"><span class="line-clamp-2">{{ $action->message ?: 'Deploy failed' }}</span>
                                </td>
                                <td data-label="When" class="px-4 py-3 text-fg-muted">{{ $action->created_at->diffForHumans() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            @endif
        </section>
    </div>
</x-app-layout>
