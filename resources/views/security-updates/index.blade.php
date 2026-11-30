<x-app-layout :title="$site->name . ' · Pilot Security'" :currentSite="$site">
    <x-page-header title="Pilot Security" icon="lucide:shield-check" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Pilot Security'],
    ]">
        <x-slot:meta>Automated Composer advisory detection and safely tested dependency updates.</x-slot:meta>
        <x-slot:actions>
            @if ($site->pilot_security_updates_enabled)
                <form method="POST" action="{{ route('security-updates.check', $site->slug) }}">@csrf
                    <x-button variant="secondary" icon="lucide:scan-line">Run audit</x-button>
                </form>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr),360px]">
        <div class="space-y-5">
            <x-card title="Security updates" subtitle="Pilot never merges or deploys an update to production.">
                @if (!$site->pilot_security_updates_enabled)
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Pilot Security Updates is disabled.</div>
                @elseif ($tasks->isEmpty())
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">No active security findings. Pilot checks
                        nightly.</div>
                @else
                    <div class="divide-y divide-slate-200">
                        @foreach ($tasks as $task)
                            <a class="block py-4 first:pt-0 last:pb-0" href="{{ route('security-updates.show', [$site->slug, $task]) }}">
                                <div class="flex items-center justify-between gap-3">
                                    <div>
                                        <p class="font-semibold text-slate-900">{{ $task->advisoryFindings()->pluck('package')->unique()->implode(', ') }}</p>
                                        <p class="text-xs text-slate-500">Run #{{ $task->id }} · {{ $task->advisoryFindings()->count() }}
                                            {{ Str::plural('advisory', $task->advisoryFindings()->count()) }}</p>
                                    </div>
                                    <x-badge :tone="$task->state->value === 'ready_for_review' ? 'success' : ($task->state->value === 'failed' ? 'danger' : 'warning')">{{ str($task->state->value)->headline() }}</x-badge>
                                </div>
                            </a>
                        @endforeach
                    </div>
                    <div class="mt-4">{{ $tasks->links() }}</div>
                @endif
            </x-card>
        </div>
        <aside>
            <x-card title="Pilot activity" subtitle="A durable audit trail of security automation.">
                <div class="space-y-4">
                    @forelse ($events as $event)
                        <div class="border-l-2 border-purple-200 pl-3">
                            <p class="text-sm font-medium text-slate-800">{{ $event->message }}</p>
                            <p class="mt-1 text-xs text-slate-400">{{ $event->created_at->diffForHumans() }}</p>
                        </div>
                    @empty
                        <p class="text-sm text-slate-500">No Pilot activity yet.</p>
                    @endforelse
                </div>
            </x-card>
        </aside>
    </div>
</x-app-layout>
