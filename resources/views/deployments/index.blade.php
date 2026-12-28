@php
    $overview = app(\App\Services\SiteOverview::class);
    $production = $environments->firstWhere('type', 'production');
    // The release banner follows the picker: the chosen environment, or Production when every environment is listed.
    $releaseEnv = $env ?? $production;
    $waiting = $releaseEnv ? $releaseEnv->pendingDeployments()->get() : collect();
    $canDeploy = auth()->user()?->can('deploy', $site) ?? false;
    // The newest attempt and the version actually running are different facts once a deploy fails.
    $lastAttempt = $releaseEnv
        ? $releaseEnv
            ->deployments()
            ->whereNotIn('status', ['queued'])
            ->latest()
            ->first()
        : null;
    $running = $lastAttempt?->status === 'failed' ? $releaseEnv->deployments()->where('status', 'success')->latest()->first() : null;
@endphp
<x-app-layout title="Deployments" :currentSite="$site">
    <x-page-header title="Deployments" subtitle="What was released, where and when, with the log of each deploy." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Deployments'],
    ]" />

    @include('components.partials.environment-picker', ['environments' => $environments, 'env' => $env, 'all' => true])

    @if ($liveActions->isNotEmpty())
        <div class="mb-6 space-y-4" data-live-deploys>
            @foreach ($liveActions as $liveAction)
                <x-live-action-strip :action="$liveAction" :site="$site" />
            @endforeach
        </div>
    @endif

    @if ($releaseEnv && $waiting->isNotEmpty())
        @php $first = $waiting->first(); @endphp
        <x-lifna::alert tone="info" :live="false" class="mb-6" data-deploy-waiting
            title="{{ $waiting->count() }} {{ $waiting->count() === 1 ? 'deploy is' : 'deploys are' }} waiting for release to {{ $overview->environmentLabel($releaseEnv) }}">
            {{ \Illuminate\Support\Str::limit(strtok((string) ($first->commit_message ?? $first->branch), "\n"), 80) }}
            (<span class="font-mono text-xs">{{ substr($first->commit_hash ?? '', 0, 7) ?: 'no hash' }}</span>) was pushed
            {{ $first->created_at->diffForHumans() }}.
            {{ $releaseEnv->isProduction() ? 'Production deploys wait until someone releases them.' : 'Deploys to this environment are manual.' }}
            @if ($canDeploy)
                <x-slot:actions>
                    <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $releaseEnv->slug]) }}">
                        @csrf
                        <x-lifna::button type="submit" icon="lucide:rocket" :disabled="$releaseEnv->status === 'deploying'">
                            {{ $releaseEnv->status === 'deploying' ? 'Deploy in progress' : 'Release to ' . $overview->environmentLabel($releaseEnv) }}
                        </x-lifna::button>
                    </form>
                </x-slot:actions>
            @endif
        </x-lifna::alert>
    @endif

    @if ($lastAttempt?->status === 'failed')
        <x-lifna::alert :tone="$running ? 'warning' : 'danger'" :live="false" class="mb-6" data-deploy-last-failed
            title="The last deploy to {{ $overview->environmentLabel($releaseEnv) }} failed">
            @if ($running)
                Still running
                {{ \Illuminate\Support\Str::limit(strtok((string) ($running->commit_message ?: $running->branch), "\n"), 60) }}
                (<span class="font-mono text-xs">{{ substr($running->commit_hash ?? '', 0, 7) ?: 'no hash' }}</span>), deployed
                {{ $running->created_at->diffForHumans() }}.
            @else
                Nothing has deployed successfully yet, so this environment is not live.
            @endif
            <x-lifna::link :href="route('deployments.show', [$site->slug, $lastAttempt->id])">See where it stopped</x-lifna::link>
        </x-lifna::alert>
    @endif

    @if ($deployments->isEmpty())
        <div class="rounded-card border border-line bg-surface">
            <x-empty-state icon="lucide:rocket" title="No deployments yet"
                description="Push to the environment's branch, or deploy it from its page, and the history appears here." />
        </div>
    @else
        <x-lifna::table caption="Deployments, newest first">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Change</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Environment</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Started by</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Duration</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                    <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Log</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($deployments as $d)
                    @php
                        [$tone, $state] = match ($d->status) {
                            'success' => ['success', 'Succeeded'],
                            'failed' => ['danger', 'Failed'],
                            'running', 'pending' => ['info', 'Deploying'],
                            'queued' => ['neutral', 'Waiting'],
                            'cancelled' => ['neutral', $d->replacedById() === null ? 'Cancelled' : 'Replaced'],
                            default => ['neutral', ucfirst((string) $d->status)],
                        };
                        $change = \Illuminate\Support\Str::limit(strtok((string) ($d->commit_message ?: 'Deploy of ' . $d->branch), "\n"), 80);
                        $envName = $d->environment ? $overview->environmentLabel($d->environment) : 'Deleted environment';
                        $who = $d->triggeredBy?->name;
                        $startedBy = match (true) {
                            $d->trigger === 'auto' => 'Push to ' . $d->branch,
                            $who !== null => ($d->environment?->isProduction() ? 'Released by ' : 'Started by ') . $who,
                            default => 'Lifna',
                        };
                        $ran = $d->status !== 'queued' && $d->replacedById() === null;
                        $replacement = $replacements->get($d->replacedById());
                        $liveAction = $d->isInProgress() ? $liveActions->firstWhere('environment_id', $d->environment_id) : null;
                    @endphp
                    <tr>
                        <td data-primary class="px-4 py-3">
                            <a href="{{ route('deployments.show', [$site->slug, $d->id]) }}"
                                class="line-clamp-2 max-w-md break-words font-medium text-fg hover:underline hover:underline-offset-4">{{ $change }}</a>
                            <span class="mt-0.5 block font-mono text-xs text-fg-muted">{{ substr($d->commit_hash ?? '', 0, 7) ?: '#' . $d->id }}</span>
                        </td>
                        <td data-label="Status" class="px-4 py-3"><x-lifna::badge :tone="$tone" :pulse="$tone === 'info'">{{ $state }}</x-lifna::badge>
                            @if ($liveAction)
                                <span class="mt-1 block text-xs text-fg-muted"
                                    data-live-step-for="{{ $liveAction->id }}">{{ $liveAction->currentStepLine() }}</span>
                            @elseif ($replacement)
                                <span class="mt-1 block text-xs text-fg-muted">by <x-lifna::link :subtle="true" class="font-mono"
                                        :href="route('deployments.show', [$site->slug, $replacement->id])">{{ $replacement->shortCommit() }}</x-lifna::link></span>
                            @endif
                        </td>
                        <td data-label="Environment" class="px-4 py-3">{{ $envName }}</td>
                        <td data-label="Started by" class="px-4 py-3 text-fg-muted">{{ $startedBy }}</td>
                        <td data-label="Duration" class="whitespace-nowrap px-4 py-3 font-mono text-xs text-fg-muted">
                            {{ $d->duration_formatted ?: ($d->isInProgress() ? 'Running' : 'None') }}</td>
                        <td data-label="When" class="whitespace-nowrap px-4 py-3 text-fg-muted"><time datetime="{{ $d->created_at->toIso8601String() }}"
                                title="{{ $d->created_at->format('j M Y, H:i') }} UTC">{{ $d->created_at->diffForHumans() }}</time></td>
                        <td class="whitespace-nowrap px-4 py-3 sm:text-right">
                            @if ($ran)
                                <x-lifna::button variant="secondary" size="sm" icon="lucide:scroll-text" :href="route('deployments.show', [$site->slug, $d->id])"
                                    aria-label="View log for {{ $change }} on {{ $envName }}">View log</x-lifna::button>
                            @else
                                <span class="text-xs text-fg-muted">{{ $d->replacedById() !== null ? 'Did not run' : 'No log until it runs' }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <div class="mt-4">{{ $deployments->links() }}</div>
    @endif

    @if ($liveActions->isNotEmpty())
        <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
            document.addEventListener('lifna:action-progress', event => {
                const line = document.querySelector(`[data-live-step-for="${event.detail.id}"]`);
                if (line && event.detail.step_line && line.textContent !== event.detail.step_line) line.textContent = event.detail.step_line;
            });
            // The list, the release banner and the last-failed notice are drawn on the server.
            document.addEventListener('lifna:action-complete', () => window.location.reload());
        </script>
    @endif
</x-app-layout>
