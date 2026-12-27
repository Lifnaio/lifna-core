@php
    $siteContext = $siteContext ?? null;
    $canAdd = $siteContext !== null || config('lifna.features.client_access');
    $taskRoute = fn(string $name, array $parameters = []) => $siteContext
        ? route('sites.tasks.' . $name, array_merge([$siteContext->slug], $parameters))
        : route('agency.tasks.' . $name, $parameters);
@endphp

<x-app-layout title="Client Tasks">
    <x-page-header title="Client tasks" :subtitle="$siteContext ? 'Draft, test, approve, and archive work for ' . $siteContext->name . '.' : 'Draft, test, approve, and archive client work.'">
        <x-slot:actions>
            @if ($canAdd)
                <x-button :href="$taskRoute('index', ['tab' => 'new']) . '#new-task'" icon="lucide:plus">New task</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-lifna::tabs label="Tasks" class="mb-6">
        @foreach (array_filter([['current', 'Current', $currentTasks->count()], ['archived', 'Archived', $archivedTasks->count()], $canAdd ? ['new', 'New task', null] : null]) as [$tab, $label, $count])
            <x-lifna::tab :href="$taskRoute('index', ['tab' => $tab]) . ($tab === 'new' ? '#new-task' : '')" :active="$activeTab === $tab" :count="$count">{{ $label }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    @if ($errors->any())
        <x-lifna::alert tone="danger" class="mb-6">{{ $errors->first() }}</x-lifna::alert>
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
                <div class="divide-y divide-line">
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
                                        <h2 class="truncate text-sm font-medium text-fg">{{ $task->title }}</h2>
                                        <x-badge :tone="$tone">{{ ucfirst($task->status) }}</x-badge>
                                        @if ($task->client_can_approve)
                                            <x-badge tone="neutral">Client approval</x-badge>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-xs text-fg-muted">
                                        {{ $site?->name ?? 'Site removed' }}
                                        @if ($env)
                                            <span aria-hidden="true">·</span>
                                            {{ $env->status === 'draft' ? 'Draft environment ready' : 'Environment ' . $env->status }}
                                            <span aria-hidden="true">·</span>
                                            <code class="font-mono">{{ $env->branch }}</code>
                                        @endif
                                    </p>
                                    <p class="mt-3 line-clamp-2 text-sm text-fg-muted">{{ $task->prompt }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 lg:justify-end">
                                    @if ($site && $env && $env->status === 'draft' && !$task->isArchived())
                                        @if ($canAdd)
                                            <form method="POST" action="{{ $taskRoute('spin-up', [$task]) }}">
                                                @csrf
                                                <x-button size="sm" icon="lucide:play">Spin up</x-button>
                                            </form>
                                        @endif
                                    @elseif ($site && $env)
                                        <x-button :href="route('environments.show', [$site->slug, $env->slug])" size="sm" variant="secondary" icon="lucide:external-link">Open environment</x-button>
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
        @if ($sites->isEmpty())
            <x-empty-state icon="lucide:globe" title="No client sites yet" description="Create a client site before opening task work." />
        @else
            <form method="POST" action="{{ $taskRoute('store') }}" class="space-y-4">
                @csrf
                <div class="grid gap-4 lg:grid-cols-2">
                    @unless ($siteContext)
                        <div>
                            <x-lifna::label for="site_id">Client site</x-lifna::label>
                            <x-lifna::select id="site_id" name="site_id" required>
                                @foreach ($sites as $site)
                                    <option value="{{ $site->id }}" @selected((int) old('site_id') === $site->id)>{{ $site->name }}</option>
                                @endforeach
                            </x-lifna::select>
                        </div>
                    @endunless
                    <div>
                        <x-lifna::label for="title">Task title</x-lifna::label>
                        <x-lifna::input id="title" name="title" value="{{ old('title') }}" required maxlength="160" :error="$errors->get('title')" />
                    </div>
                </div>
                <div>
                    <x-lifna::label for="prompt">Client prompt</x-lifna::label>
                    <x-lifna::textarea id="prompt" name="prompt" rows="8" required :error="$errors->get('prompt')">{{ old('prompt') }}</x-lifna::textarea>
                </div>
                <x-lifna::checkbox name="client_can_approve" value="1" :checked="(bool) old('client_can_approve')" label="The client can approve this once they pay for hosting"
                    description="Approving still needs their normal permission to deploy the site." />
                <div class="flex justify-end">
                    <x-button type="submit" icon="lucide:plus">Create draft task</x-button>
                </div>
            </form>
        @endif
    </x-card>
</x-app-layout>
