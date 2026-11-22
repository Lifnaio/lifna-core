<x-app-layout title="Pilot Security Updates">
    <x-page-header title="Pilot security updates" subtitle="Updates ready for review or needing intervention across your sites." icon="lucide:shield-check">
        <x-slot:actions><x-button :href="route('dashboard')" variant="secondary" icon="lucide:arrow-left">Dashboard</x-button></x-slot:actions>
    </x-page-header>
    <x-card padding="p-0">
        @if ($tasks->isEmpty())
            <x-empty-state icon="lucide:shield-check" title="Security updates are up to date" description="No Pilot updates currently need your attention." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($tasks as $task)
                    <li class="px-5 py-4 flex items-center justify-between gap-4">
                        <div><a href="{{ route('security-updates.show', [$task->site->slug, $task]) }}"
                                class="font-semibold text-sm text-slate-900 hover:text-purple-700">{{ $task->site->name }}</a>
                            <p class="mt-1 text-xs text-slate-500">{{ $task->advisoryFindings()->pluck('package')->unique()->implode(', ') }} ·
                                {{ str($task->state->value)->headline() }}</p>
                        </div>
                        <x-button :href="route('security-updates.show', [$task->site->slug, $task])" variant="ghost" size="sm" iconRight="lucide:arrow-right">Review</x-button>
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-slate-100 px-5 py-3">{{ $tasks->links() }}</div>
        @endif
    </x-card>
</x-app-layout>
