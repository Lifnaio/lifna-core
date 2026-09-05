<x-app-layout :title="'Pilot task · ' . $site->name" :currentSite="$site">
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
                            <a class="text-purple-700" href="{{ $task->environment->url }}">Open environment</a>
                        @else
                            Not created
                        @endif
                    </dd>
                </div>
            </dl>
            @if ($task->pull_request_url)
                <x-button class="mt-5" :href="$task->pull_request_url" icon="lucide:git-pull-request">Review pull request</x-button>
            @endif
            <p class="mt-5 rounded-lg bg-slate-50 p-3 text-sm text-slate-600">This update has not been deployed to production.</p>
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
