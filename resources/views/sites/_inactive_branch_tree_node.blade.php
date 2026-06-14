@props(['branch', 'site', 'depth' => 1, 'isLast' => true, 'canAddEnv' => false, 'devEnv' => null, 'sourceOptions' => null])
@php
    $parentOptions = collect($sourceOptions ?? [])->values();
@endphp

<div class="relative {{ $depth > 0 ? 'pl-7' : '' }}">
    @if ($depth > 0)
        <span class="absolute left-0 top-0 w-px bg-slate-200 {{ $isLast ? 'h-7' : 'bottom-0' }}"></span>
        <span class="absolute left-0 top-7 h-px w-5 bg-slate-200"></span>
    @endif

    <div class="flex flex-col gap-3 rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-slate-600">Inactive</span>
                <code class="truncate font-mono text-sm font-semibold text-slate-800">{{ $branch }}</code>
            </div>
            <p class="mt-1 text-xs text-slate-500">GitHub branch not provisioned yet.</p>
        </div>

        @if ($canAddEnv)
            @if ($branch === $site->git_develop_branch && !$devEnv)
                <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}" class="shrink-0">
                    @csrf
                    <x-button variant="secondary" size="sm" icon="lucide:play">Activate</x-button>
                </form>
            @else
                <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}"
                    class="flex shrink-0 flex-col gap-2 sm:flex-row sm:items-center">
                    @csrf
                    <input type="hidden" name="branch" value="{{ $branch }}">
                    @if ($parentOptions->isNotEmpty())
                        <label class="inline-flex items-center gap-2 text-xs text-slate-500">
                            <span>from</span>
                            <select name="source"
                                class="rounded-lg border-slate-200 bg-white py-1 pl-2 pr-7 text-xs font-medium text-slate-700 shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                @foreach ($parentOptions as $sourceEnv)
                                    <option value="{{ $sourceEnv->slug }}" @selected($sourceEnv->isProduction())>{{ $sourceEnv->name }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <x-button variant="secondary" size="sm" icon="lucide:play">Activate</x-button>
                </form>
            @endif
        @else
            <x-button variant="secondary" size="sm" icon="lucide:lock" disabled>Plan limit reached</x-button>
        @endif
    </div>
</div>
