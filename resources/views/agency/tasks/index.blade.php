@php
    $siteContext = $siteContext ?? null;
    $taskRoute = fn(string $name, array $parameters = []) => $siteContext
        ? route('sites.tasks.' . $name, array_merge([$siteContext->slug], $parameters))
        : route('agency.tasks.' . $name, $parameters);
@endphp

<x-app-layout title="Client Tasks">
    <x-page-header title="Client tasks" :subtitle="$siteContext ? 'Draft, test, approve, and archive work for ' . $siteContext->name . '.' : 'Draft, test, approve, and archive client work.'" icon="lucide:list-checks">
        <x-slot:actions>
            <x-button :href="$taskRoute('index', ['tab' => 'new']) . '#new-task'" icon="lucide:plus">New task</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="mb-5 flex flex-wrap gap-2">
        @foreach ([['current', 'Current tasks', $currentTasks->count()], ['archived', 'Archived', $archivedTasks->count()], ['new', 'Create new', null]] as [$tab, $label, $count])
            @php
                $active = $activeTab === $tab;
            @endphp
            <a href="{{ $taskRoute('index', ['tab' => $tab]) }}{{ $tab === 'new' ? '#new-task' : '' }}"
                class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold ring-1 transition {{ $active ? 'bg-slate-950 text-white ring-slate-950' : 'bg-white text-slate-700 ring-slate-200 hover:bg-slate-50' }}">
                <span>{{ $label }}</span>
                @if ($count !== null)
                    <span
                        class="rounded-full px-2 py-0.5 text-xs {{ $active ? 'bg-white/15 text-white' : 'bg-slate-100 text-slate-600' }}">{{ $count }}</span>
                @endif
            </a>
        @endforeach
    </div>

    @if (session('success'))
        <x-card tone="success" padding="px-5 py-3" class="mb-5">
            <p class="text-sm text-emerald-800">{{ session('success') }}</p>
        </x-card>
    @endif

    @if ($errors->any())
        <x-card tone="danger" padding="px-5 py-3" class="mb-5">
            <p class="text-sm font-semibold text-red-900">{{ $errors->first() }}</p>
        </x-card>
    @endif

    @php
        $visibleTasks = $activeTab === 'archived' ? $archivedTasks : $currentTasks;
    @endphp
    @if ($activeTab !== 'new')
        <x-card padding="p-0" class="mb-6">
            @if ($visibleTasks->isEmpty())
                <x-empty-state icon="lucide:list-checks" :title="$activeTab === 'archived' ? 'No archived tasks' : 'No current tasks'"
                    description="Create a task from a client prompt to reserve a draft environment for testing." />
            @else
                <div class="divide-y divide-slate-100">
                    @foreach ($visibleTasks as $task)
                        @php
                            $env = $task->environment;
                            $site = $task->site;
                            $tone = match ($task->status) {
                                'approved' => 'success',
                                'archived' => 'neutral',
                                default => 'info',
                            };
                        @endphp
                        <div class="px-5 py-4">
                            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h2 class="truncate text-sm font-semibold text-slate-950">{{ $task->title }}</h2>
                                        <x-badge :tone="$tone">{{ ucfirst($task->status) }}</x-badge>
                                        @if ($task->client_can_approve)
                                            <x-badge tone="purple" icon="lucide:user-check">Client approval</x-badge>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-xs text-slate-500">
                                        {{ $site?->name ?? 'Site removed' }}
                                        @if ($env)
                                            <span class="text-slate-300">/</span>
                                            {{ $env->status === 'draft' ? 'Draft env ready' : 'Env ' . $env->status }}
                                            <span class="text-slate-300">/</span>
                                            <code class="font-mono">{{ $env->branch }}</code>
                                        @endif
                                    </p>
                                    <p class="mt-3 line-clamp-2 text-sm text-slate-600">{{ $task->prompt }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 lg:justify-end">
                                    @if ($site && $env && $env->status === 'draft' && !$task->isArchived())
                                        <form method="POST" action="{{ $taskRoute('spin-up', [$task]) }}">
                                            @csrf
                                            <x-button size="sm" icon="lucide:play">Spin up</x-button>
                                        </form>
                                    @elseif ($site && $env)
                                        <x-button :href="route('environments.show', [$site->slug, $env->slug])" size="sm" variant="secondary" icon="lucide:external-link">Open env</x-button>
                                    @endif

                                    @if ($site && $env && !$task->isApproved() && !$task->isArchived())
                                        <form method="POST" action="{{ $taskRoute('approve', [$task]) }}">
                                            @csrf
                                            <x-button size="sm" variant="primary" icon="lucide:git-merge">Approve</x-button>
                                        </form>
                                    @endif

                                    @if (!$task->isArchived())
                                        <form method="POST" action="{{ $taskRoute('archive', [$task]) }}">
                                            @csrf
                                            <x-button size="sm" variant="secondary" icon="lucide:archive">Archive</x-button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>
    @endif

    <x-card id="new-task" title="Create task" subtitle="Paste the client prompt and Lifna will reserve a draft environment for review.">
        @if ($siteContext && !$agency)
            <x-empty-state icon="lucide:building-2" title="Link an agency first"
                description="Client task automation needs this site to be attached to an agency before draft environments can be reserved." />
        @elseif ($sites->isEmpty())
            <x-empty-state icon="lucide:globe" title="No client sites yet" description="Create a client site before opening task work." />
        @else
            <form method="POST" action="{{ $taskRoute('store') }}" class="space-y-4">
                @csrf
                <div class="grid gap-4 lg:grid-cols-2">
                    @unless ($siteContext)
                        <div>
                            <label for="site_id" class="block text-sm font-semibold text-slate-800">Client site</label>
                            <select id="site_id" name="site_id" required
                                class="mt-1 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
                                @foreach ($sites as $site)
                                    <option value="{{ $site->id }}" @selected((int) old('site_id') === $site->id)>{{ $site->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endunless
                    <div>
                        <label for="title" class="block text-sm font-semibold text-slate-800">Task title</label>
                        <input id="title" name="title" type="text" value="{{ old('title') }}" required maxlength="160"
                            class="mt-1 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
                    </div>
                </div>
                <div>
                    <label for="prompt" class="block text-sm font-semibold text-slate-800">Client prompt</label>
                    <textarea id="prompt" name="prompt" rows="8" required
                        class="mt-1 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">{{ old('prompt') }}</textarea>
                </div>
                <label class="flex items-start gap-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-3">
                    <input type="checkbox" name="client_can_approve" value="1" @checked(old('client_can_approve'))
                        class="mt-1 rounded border-slate-300 text-purple-700 focus:ring-purple-500">
                    <span>
                        <span class="block text-sm font-semibold text-slate-900">Client can approve when they pay for hosting</span>
                        <span class="block text-xs text-slate-500">Approval still requires their normal site deploy permissions.</span>
                    </span>
                </label>
                <div class="flex justify-end">
                    <x-button type="submit" icon="lucide:plus">Create draft task</x-button>
                </div>
            </form>
        @endif
    </x-card>
</x-app-layout>
