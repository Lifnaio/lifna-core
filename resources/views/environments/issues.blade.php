<x-app-layout :title="$env->name . ' — Issues'" :currentSite="$site">
    <div class="max-w-5xl mx-auto space-y-6">
        <x-page-header title="Issues — {{ $env->name }}" subtitle="Unhandled errors from this environment, grouped by cause." icon="lucide:bug"
            :breadcrumbs="[
                ['label' => 'Sites', 'url' => route('sites.index')],
                ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
                ['label' => 'Issues'],
            ]" />

        <nav class="flex flex-wrap gap-2" aria-label="Filter issues">
            @foreach (['open' => 'Open', 'resolved' => 'Resolved', 'ignored' => 'Ignored', 'all' => 'All'] as $value => $label)
                <a href="{{ route('environments.issues', [$site->slug, $env->slug, 'status' => $value]) }}" @class([
                    'px-3 py-1.5 rounded-lg text-sm font-medium border',
                    'bg-accent-solid text-accent-on border-accent' => $status === $value,
                    'bg-surface text-fg-muted border-line hover:bg-subtle' =>
                        $status !== $value,
                ])
                    @if ($status === $value) aria-current="page" @endif>
                    {{ $label }}
                    @if ($value !== 'all')
                        <span class="ml-1 opacity-75">{{ $counts[$value] ?? 0 }}</span>
                    @endif
                </a>
            @endforeach
        </nav>

        <x-card padding="p-0">
            @if ($issues->isEmpty())
                <x-empty-state icon="lucide:party-popper" title="No {{ $status === 'all' ? '' : $status }} issues"
                    description="Uncaught exceptions and PHP fatal errors on {{ $env->name }} will show up here." />
            @else
                <ul class="divide-y divide-line">
                    @foreach ($issues as $issue)
                        <li>
                            <a href="{{ route('environments.issues.show', [$site->slug, $env->slug, $issue->id]) }}"
                                class="flex flex-col gap-2 px-5 py-4 hover:bg-subtle sm:flex-row sm:items-center sm:justify-between">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="text-xs font-mono text-fg-subtle">#{{ $issue->id }}</span>
                                        <span class="font-semibold text-fg truncate">{{ $issue->type }}</span>
                                        @if ($issue->status === 'resolved')
                                            <x-badge tone="success">Resolved</x-badge>
                                        @elseif ($issue->status === 'ignored')
                                            <x-badge tone="neutral">Ignored</x-badge>
                                        @endif
                                    </div>
                                    <p class="text-sm text-fg-muted truncate">{{ $issue->message }}</p>
                                    @if ($issue->file)
                                        <p class="text-xs font-mono text-fg-subtle truncate">{{ $issue->file }}:{{ $issue->line }}</p>
                                    @endif
                                </div>
                                <dl class="flex shrink-0 gap-6 text-sm">
                                    <div>
                                        <dt class="text-xs text-fg-muted">Events</dt>
                                        <dd class="font-semibold text-fg">{{ number_format($issue->occurrences) }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-fg-muted">Last seen</dt>
                                        <dd class="text-fg" title="{{ $issue->last_seen_at->toIso8601String() }}">
                                            {{ $issue->last_seen_at->diffForHumans() }}</dd>
                                    </div>
                                </dl>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        {{ $issues->links() }}
    </div>
</x-app-layout>
