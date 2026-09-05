<x-app-layout :title="'Pilot task · ' . $site->name" :currentSite="$site">
    @php
        $codeChanges = $task->validations->firstWhere('type', 'code_changes');
        $configChanges = $task->validations->firstWhere('type', 'config_changes');
        $githubReviewUrl = $task->pull_request_url ?: $task->githubCompareUrl();
    @endphp
    <x-page-header title="Security update" icon="lucide:shield-check" :breadcrumbs="[
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Pilot Security', 'url' => route('security-updates.index', $site->slug)],
        ['label' => $task->finding->advisory_id],
    ]" />
    <div class="space-y-5">
        <x-card :title="$task->finding->package" :subtitle="$task->finding->title ?: $task->finding->advisory_id">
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
                    <dt class="text-slate-500">Current version</dt>
                    <dd>{{ $task->finding->installed_version ?: 'Unknown' }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Proposed version</dt>
                    <dd>{{ $task->finding->fixed_version ?: 'Planning' }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">CI</dt>
                    <dd>{{ str($task->ci_status ?: 'not started')->headline() }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Test environment</dt>
                    <dd>
                        @if ($task->environment?->url)
                            <a class="text-purple-700 hover:text-purple-900" href="{{ $task->environment->url }}">Open environment</a>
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
