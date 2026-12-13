@php
    // Consecutive core/contrib/vendor frames collapse into one row, like the app frames' neighbours.
    $groups = [];
    foreach ($frames as $frame) {
        $last = array_key_last($groups);
        if ($frame['vendor'] && $last !== null && $groups[$last]['vendor']) {
            $groups[$last]['frames'][] = $frame;
        } else {
            $groups[] = ['vendor' => $frame['vendor'], 'frames' => [$frame]];
        }
    }
    $firstAppFrameOpened = false;
@endphp
<x-app-layout :title="$issue->type . ' — ' . $env->name" :currentSite="$site">
    <div class="max-w-5xl mx-auto space-y-6">
        <x-page-header title="Issue #{{ $issue->id }}" icon="lucide:bug" :breadcrumbs="[
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
            ['label' => 'Issues', 'url' => route('environments.issues', [$site->slug, $env->slug])],
            ['label' => '#' . $issue->id],
        ]" />

        <x-card>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <x-badge tone="danger">Unhandled</x-badge>
                        @if ($issue->status === 'resolved')
                            <x-badge tone="success">Resolved</x-badge>
                        @elseif ($issue->status === 'ignored')
                            <x-badge tone="neutral">Ignored</x-badge>
                        @endif
                    </div>
                    <h1 class="mt-2 text-lg font-semibold text-slate-900 break-words">{{ $issue->type }}</h1>
                    <p class="mt-1 text-sm text-slate-700 break-words whitespace-pre-line">{{ $issue->message }}</p>
                </div>
                <div class="flex shrink-0 gap-2">
                    @foreach ($issue->isOpen() ? ['resolved' => ['Resolve', 'lucide:check', 'primary'], 'ignored' => ['Ignore', 'lucide:eye-off', 'secondary']] : ['open' => ['Reopen', 'lucide:rotate-ccw', 'secondary']] as $value => [$label, $icon, $variant])
                        <form method="POST" action="{{ route('environments.issues.update', [$site->slug, $env->slug, $issue->id]) }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="status" value="{{ $value }}">
                            <x-button size="sm" :variant="$variant" :icon="$icon">{{ $label }}</x-button>
                        </form>
                    @endforeach
                </div>
            </div>

            <dl class="mt-6 grid grid-cols-2 gap-4 border-t border-slate-100 pt-4 text-sm sm:grid-cols-5">
                <div>
                    <dt class="text-xs text-slate-500">ID</dt>
                    <dd class="font-mono text-slate-900">{{ $issue->id }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Age</dt>
                    <dd class="text-slate-900" title="{{ $issue->first_seen_at->toIso8601String() }}">{{ $issue->first_seen_at->diffForHumans(null, true) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Last seen</dt>
                    <dd class="text-slate-900" title="{{ $issue->last_seen_at->toIso8601String() }}">{{ $issue->last_seen_at->diffForHumans() }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">First seen in</dt>
                    <dd class="font-mono text-slate-900">
                        @if ($commitUrl = $site->gitCommitUrl($issue->first_seen_commit))
                            <a href="{{ $commitUrl }}" target="_blank" rel="noopener"
                                class="text-purple-700 hover:underline">{{ $issue->shortCommit() }}</a>
                        @else
                            {{ $issue->shortCommit() ?? '—' }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Location</dt>
                    <dd class="font-mono text-slate-900 truncate" title="{{ $issue->file }}:{{ $issue->line }}">
                        {{ $issue->file ? basename($issue->file) . ':' . $issue->line : '—' }}</dd>
                </div>
            </dl>
        </x-card>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <x-card>
                <p class="text-sm font-medium text-slate-500">Occurrences</p>
                <div class="mt-2 flex items-end gap-6">
                    <div>
                        <p class="text-2xl font-semibold text-slate-900">{{ number_format($issue->occurrences) }}</p>
                        <p class="text-xs text-slate-500">Total</p>
                    </div>
                    <div>
                        <p class="text-2xl font-semibold text-slate-900">{{ number_format($occurrencesLastDay) }}</p>
                        <p class="text-xs text-slate-500">Last day</p>
                    </div>
                </div>
            </x-card>
            <x-card>
                <p class="text-sm font-medium text-slate-500">Impacted signed-in users</p>
                <div class="mt-2 flex items-end gap-6">
                    <div>
                        <p class="text-2xl font-semibold text-slate-900">{{ number_format($impactedUsers) }}</p>
                        <p class="text-xs text-slate-500">Total</p>
                    </div>
                    <div>
                        <p class="text-2xl font-semibold text-slate-900">{{ number_format($impactedUsersLastDay) }}</p>
                        <p class="text-xs text-slate-500">Last day</p>
                    </div>
                </div>
            </x-card>
        </div>

        <x-card title="Stack trace" padding="p-0">
            @if ($frames === [])
                <p class="px-5 py-4 text-sm text-slate-500">No stack trace was captured for this error.</p>
            @else
                <ol class="divide-y divide-slate-100">
                    @foreach ($groups as $group)
                        @if ($group['vendor'])
                            <li>
                                <details class="group">
                                    <summary
                                        class="flex cursor-pointer list-none items-center gap-2 px-5 py-2.5 text-xs font-medium text-slate-500 hover:bg-slate-50">
                                        <iconify-icon icon="lucide:chevron-right" class="transition-transform group-open:rotate-90"></iconify-icon>
                                        {{ count($group['frames']) }} vendor {{ Str::plural('frame', count($group['frames'])) }}
                                    </summary>
                                    <ol class="bg-slate-50 px-5 pb-3 space-y-1">
                                        @foreach ($group['frames'] as $frame)
                                            <li class="font-mono text-xs text-slate-500 break-all">
                                                {{ $frame['function'] ?? '{main}' }}
                                                <span class="text-slate-400">{{ $frame['file'] . ($frame['line'] ? ':' . $frame['line'] : '') }}
                                                </span>
                                            </li>
                                        @endforeach
                                    </ol>
                                </details>
                            </li>
                        @else
                            @foreach ($group['frames'] as $frame)
                                @php
                                    $open = !$firstAppFrameOpened && $frame['context'] !== [];
                                    $firstAppFrameOpened = $firstAppFrameOpened || $open;
                                @endphp
                                <li>
                                    <details class="group" @if ($open) open @endif>
                                        <summary class="flex cursor-pointer list-none flex-col gap-0.5 px-5 py-3 hover:bg-slate-50">
                                            <span class="font-mono text-sm font-semibold text-slate-900 break-all">{{ $frame['function'] ?? '{main}' }}</span>
                                            <span
                                                class="font-mono text-xs text-slate-500 break-all">{{ $frame['file'] . ($frame['line'] ? ':' . $frame['line'] : '') }}
                                            </span>
                                        </summary>
                                        @if ($frame['context'] !== [])
                                            <div class="overflow-x-auto bg-slate-900 py-3 font-mono text-xs leading-5 text-slate-200">
                                                @foreach ($frame['context'] as $number => $source)
                                                    <div @class([
                                                        'flex px-5',
                                                        'bg-red-500/25 text-white' => $number === $frame['line'],
                                                    ])><span
                                                            class="w-12 shrink-0 select-none pr-4 text-right text-slate-500">{{ $number }}</span><span
                                                            class="whitespace-pre">{{ $source }}</span>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @else
                                            <p class="px-5 pb-3 text-xs text-slate-500">Source not available for this frame.</p>
                                        @endif
                                    </details>
                                </li>
                            @endforeach
                        @endif
                    @endforeach
                </ol>
            @endif
        </x-card>

        @if ($recentEvents->isNotEmpty())
            <x-card title="Recent occurrences" padding="p-0">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-slate-500">
                        <tr>
                            <th class="px-5 py-2 font-medium">When</th>
                            <th class="px-5 py-2 font-medium">Request</th>
                            <th class="px-5 py-2 font-medium">Commit</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($recentEvents as $event)
                            <tr>
                                <td class="px-5 py-2 text-slate-700 whitespace-nowrap" title="{{ $event->created_at->toIso8601String() }}">
                                    {{ $event->created_at->diffForHumans() }}</td>
                                <td class="px-5 py-2 font-mono text-xs text-slate-700 break-all">
                                    {{ trim(($event->method ?? '') . ' ' . ($event->path ?? '')) ?: '—' }}</td>
                                <td class="px-5 py-2 font-mono text-xs text-slate-700">{{ $event->commit ? substr($event->commit, 0, 7) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-card>
        @endif
    </div>
</x-app-layout>
