@php
    $depth  = $depth ?? 0;
    $indent = $depth * 28;
    $badgeColors = [
        'PROD'    => 'bg-purple-100 text-purple-800',
        'DEV'     => 'bg-blue-100 text-blue-800',
        'PREVIEW' => 'bg-amber-100 text-amber-800',
    ];
@endphp
<div class="flex items-stretch min-w-0" style="padding-left: {{ $indent }}px;">
    {{-- Vertical / corner guide for nested rows --}}
    @if($depth > 0)
    <div class="flex-shrink-0 w-5 mr-2 relative">
        <span class="absolute left-0 top-0 bottom-1/2 border-l-2 border-gray-200"></span>
        <span class="absolute left-0 top-1/2 w-full border-t-2 border-gray-200"></span>
    </div>
    @endif

    <div class="flex-1 min-w-0 flex items-center justify-between p-3 bg-gray-50 hover:bg-gray-100 rounded-lg border border-gray-100 transition-colors">
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-2 h-2 rounded-full flex-shrink-0
                {{ $env->status === 'active' ? 'bg-green-500' : '' }}
                {{ in_array($env->status, ['deploying','syncing','provisioning']) ? 'bg-blue-500 animate-pulse' : '' }}
                {{ $env->status === 'failed' ? 'bg-red-500' : '' }}
                {{ !in_array($env->status, ['active','deploying','syncing','provisioning','failed']) ? 'bg-gray-400' : '' }}
            "></div>

            <span class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold rounded uppercase tracking-wide flex-shrink-0 {{ $badgeColors[$badge] ?? 'bg-gray-100 text-gray-700' }}">
                {{ $badge }}
            </span>

            <div class="min-w-0">
                <p class="text-sm font-medium text-gray-900 truncate">{{ $env->name }}</p>
                <p class="text-xs text-gray-500 truncate">
                    <a href="{{ $env->url }}" target="_blank" rel="noopener" class="text-purple-600 hover:underline">{{ $env->url }}</a>
                </p>
            </div>
        </div>

        <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}"
           class="text-xs text-purple-600 hover:text-purple-800 font-medium flex-shrink-0">Manage</a>
    </div>
</div>
