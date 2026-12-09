<x-app-layout :title="'Pilot task · ' . $site->name" :currentSite="$site">
    @php
        $findings = $task->advisoryFindings();
        $codeChanges = $task->validations->firstWhere('type', 'code_changes');
        $configChanges = $task->validations->firstWhere('type', 'config_changes');
        $githubReviewUrl = $task->pull_request_url ?: $task->githubCompareUrl();
    @endphp
    <x-page-header title="Security update" icon="lucide:shield-check" :breadcrumbs="[
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Pilot Security', 'url' => route('security-updates.index', $site->slug)],
        ['label' => 'Run #' . $task->id],
    ]" />
    @php
        $latestEvent = $task->events->sortByDesc('id')->first();
        $stageStyles = [
            'done' => ['icon' => 'lucide:circle-check', 'class' => 'text-emerald-600'],
            'current' => ['icon' => 'lucide:loader-circle', 'class' => 'text-purple-600 animate-spin'],
            'stopped' => ['icon' => 'lucide:circle-alert', 'class' => 'text-amber-600'],
            'pending' => ['icon' => 'lucide:circle', 'class' => 'text-slate-300'],
        ];
    @endphp
    <div class="space-y-5">
        @if ($majorUpgrades = $task->majorUpgrades())
            <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900" data-major-upgrade>
                <div class="flex items-center gap-2 font-semibold">
                    <iconify-icon icon="lucide:triangle-alert"></iconify-icon> Major version upgrade: review carefully
                </div>
                <p class="mt-1">Only a new major version fixes this advisory, so Pilot changed composer.json and upgraded:</p>
                <ul class="mt-2 list-disc pl-5">
                    @foreach ($majorUpgrades as $upgrade)
                        <li>{{ $upgrade }}</li>
                    @endforeach
                </ul>
                <p class="mt-2">Check the package's upgrade notes and test the features that use it. Pilot will not merge this automatically.</p>
            </div>
        @endif
        <x-card title="Progress" :subtitle="$task->isInProgress()
            ? 'This page updates automatically while the run is in progress.'
            : 'Current state: ' . str($task->state->value)->headline() . '.'">
            <ol class="space-y-3" data-pilot-progress data-poll-url="{{ route('security-updates.show', [$site->slug, $task]) }}"
                data-state="{{ $task->state->value }}" data-in-progress="{{ $task->isInProgress() ? '1' : '0' }}">
                @foreach ($task->progress() as $stage)
                    <li class="flex items-start gap-3 text-sm">
                        <iconify-icon class="mt-0.5 text-lg {{ $stageStyles[$stage['status']]['class'] }}"
                            icon="{{ $stageStyles[$stage['status']]['icon'] }}"></iconify-icon>
                        <div>
                            <p class="{{ $stage['status'] === 'pending' ? 'text-slate-400' : 'font-medium text-slate-900' }}">{{ $stage['label'] }}</p>
                            @if ($stage['at'])
                                <p class="text-xs text-slate-500" title="{{ $stage['at']->toDayDateTimeString() }}">Started {{ $stage['at']->diffForHumans() }}
                                </p>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
            @if ($task->state === \App\Enums\PilotTaskState::Failed)
                <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">The last attempt failed. Pilot retries automatically (attempt
                    {{ $task->repair_attempts }} of
                    {{ \App\Models\PilotTask::MAX_REPAIR_ATTEMPTS }}).</p>
            @endif
            @if ($latestEvent)
                <div class="mt-4 rounded-lg bg-slate-50 p-3 text-sm">
                    <p class="text-xs text-slate-500">Latest activity · <span data-pilot-latest-at>{{ $latestEvent->created_at?->diffForHumans() }}</span></p>
                    <p class="mt-1 max-h-72 overflow-auto whitespace-pre-line break-words text-slate-700" data-pilot-latest-message>{{ $latestEvent->message }}
                    </p>
                </div>
            @endif
            @if ($task->isInProgress())
                <script>
                    (() => {
                        const progress = document.querySelector('[data-pilot-progress]');
                        if (!progress) return;
                        const poll = async () => {
                            try {
                                const response = await fetch(progress.dataset.pollUrl, {
                                    headers: {
                                        Accept: 'application/json'
                                    },
                                    cache: 'no-store'
                                });
                                if (response.ok) {
                                    const data = await response.json();
                                    if (data.state !== progress.dataset.state) {
                                        window.location.reload();
                                        return;
                                    }
                                    if (data.latest_event) {
                                        const message = document.querySelector('[data-pilot-latest-message]');
                                        const at = document.querySelector('[data-pilot-latest-at]');
                                        if (message) message.textContent = data.latest_event.message;
                                        if (at) at.textContent = new Date(data.latest_event.at).toLocaleTimeString();
                                    }
                                }
                            } catch (error) {}
                            setTimeout(poll, 10000);
                        };
                        setTimeout(poll, 10000);
                    })();
                </script>
            @endif
        </x-card>
        <x-card :title="'Security update run #' . $task->id" subtitle="One branch and preview for the advisories in this run.">
            <div class="mb-5 space-y-2">
                @foreach ($findings as $finding)
                    <div class="rounded-lg bg-slate-50 p-3 text-sm">
                        <strong>{{ $finding->package }}</strong> · {{ $finding->advisory_id }}
                        <p class="text-slate-600">
                            @if ($finding->installed_version)
                                Installed {{ $finding->installed_version }} ·
                            @endif
                            {{ $finding->fixed_version ? 'Updated to ' . $finding->fixed_version : 'Update not applied yet' }}
                        </p>
                    </div>
                @endforeach
            </div>
            <dl class="grid gap-4 sm:grid-cols-2 text-sm">
                <div>
                    <dt class="text-slate-500">State</dt>
                    <dd class="font-semibold">{{ str($task->state->value)->headline() }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Branch</dt>
                    <dd class="font-mono text-xs">{{ $task->branch }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">CI</dt>
                    <dd>{{ str($task->ci_status ?: 'not started')->headline() }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Test environment</dt>
                    <dd>
                        @if ($task->environment?->status === 'active' && $task->environment?->url)
                            <a class="text-purple-700 hover:text-purple-900" href="{{ $task->environment->url }}">Open environment</a>
                        @elseif ($task->environment)
                            {{ $task->environment->status === 'paused' ? 'Inactive' : str($task->environment->status)->headline() }}
                        @else
                            Not created
                        @endif
                    </dd>
                </div>
                @if ($site->git_provider === 'github' && $githubReviewUrl)
                    <div>
                        <dt class="text-slate-500">{{ $task->pull_request_url ? 'GitHub PR' : 'GitHub branch' }}</dt>
                        <dd>
                            <a class="text-purple-700 hover:text-purple-900" href="{{ $githubReviewUrl }}">
                                {{ $task->pull_request_url ? '#' . $task->pull_request_number : 'Compare changes' }}
                            </a>
                        </dd>
                    </div>
                @endif
            </dl>
            @can('update', $site)
                @if ($task->state === \App\Enums\PilotTaskState::ReadyForReview && in_array($task->environment?->status, ['paused', 'failed'], true))
                    <form class="mt-5" method="POST" action="{{ route('security-updates.start', [$site->slug, $task]) }}">
                        @csrf
                        <x-button icon="lucide:play">Start preview</x-button>
                    </form>
                @endif
            @endcan
            <p class="mt-4 text-sm text-slate-600">Previews stay inactive after preparation. You can review and merge the code without starting a preview.</p>
            @if ($githubReviewUrl)
                <x-button class="mt-5" :href="$githubReviewUrl" icon="{{ $task->pull_request_url ? 'lucide:git-pull-request' : 'lucide:git-compare' }}">
                    {{ $task->pull_request_url ? 'Review pull request' : 'Compare GitHub branch' }}
                </x-button>
            @endif
            <p class="mt-5 rounded-lg bg-slate-50 p-3 text-sm text-slate-600">This update has not been deployed to production.</p>
        </x-card>
        <x-card title="Code changes" subtitle="Files changed by the Pilot branch compared with the default branch.">
            @if ($codeChanges)
                @if ($codeChanges->reference_url)
                    <a class="inline-flex items-center gap-2 text-sm font-semibold text-purple-700 hover:text-purple-900"
                        href="{{ $codeChanges->reference_url }}">
                        <iconify-icon icon="lucide:git-compare"></iconify-icon>
                        View full diff
                    </a>
                @endif
                <pre class="mt-4 max-h-80 overflow-auto rounded-lg bg-slate-950 p-4 text-xs leading-5 text-slate-100">{{ $codeChanges->output }}</pre>
            @else
                <p class="text-sm text-slate-500">Code change summary has not been captured yet.</p>
            @endif
        </x-card>
        <x-card title="Drupal config changes" subtitle="Pilot checks whether the dependency update leaves active configuration different from exported config.">
            @if ($configChanges)
                <div
                    class="mb-3 inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold {{ $configChanges->status === 'passed' ? 'bg-emerald-100 text-emerald-800' : ($configChanges->status === 'needs_review' ? 'bg-amber-100 text-amber-900' : 'bg-rose-100 text-rose-800') }}">
                    {{ str($configChanges->status)->headline() }}
                </div>
                <pre class="max-h-80 overflow-auto rounded-lg bg-slate-50 p-4 text-xs leading-5 text-slate-700">{{ $configChanges->output }}</pre>
            @else
                <p class="text-sm text-slate-500">Drupal config change check has not run yet.</p>
            @endif
        </x-card>
        <x-card title="Validation">
            @forelse($task->validations as $validation)
                <div class="flex justify-between border-b py-2 text-sm">
                    <span>{{ $validation->name ?: str($validation->type)->headline() }}</span><strong>{{ str($validation->status)->headline() }}</strong>
                </div>
            @empty<p class="text-sm text-slate-500">Validation has not started.</p>
            @endforelse
        </x-card>
    </div>
</x-app-layout>
