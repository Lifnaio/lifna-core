<x-app-layout :title="$env->name . ' environment'">
    @php
        $hasActiveAction = $env->actions()->whereIn('status', ['pending', 'running'])->exists();
        $isWorking = in_array($env->status, ['syncing', 'deploying', 'provisioning'], true) || $hasActiveAction;
    @endphp
    @if($isWorking)
        <script>window.lifnaAutoRefreshSeconds = 2;</script>
    @endif

    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <span>{{ $env->name }}</span>
        </div>


        <div class="flex items-start justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">{{ $env->name }}</h1>
                <p class="text-sm text-gray-500 mt-0.5">
                    <a href="{{ $env->url }}" target="_blank" class="text-purple-600 hover:underline">{{ $env->url }}</a>
                    · branch: <code class="bg-gray-100 px-1.5 py-0.5 rounded text-xs">{{ $env->branch }}</code>
                    @if($env->source)
                    · parent:
                    <a href="{{ route('environments.show', [$site->slug, $env->source->slug]) }}" class="text-purple-600 hover:underline">{{ $env->source->name }}</a>
                    @endif
                </p>
            </div>
            <div class="flex items-center gap-2">
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold
                    {{ $env->status === 'active' ? 'bg-green-100 text-green-800' : '' }}
                    {{ in_array($env->status, ['deploying','syncing','provisioning']) ? 'bg-blue-100 text-blue-800' : '' }}
                    {{ $env->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                    {{ !in_array($env->status, ['active','deploying','syncing','provisioning','failed']) ? 'bg-gray-100 text-gray-800' : '' }}
                ">{{ ucfirst($env->status) }}</span>
            </div>
        </div>

        {{-- Quick actions --}}
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ $env->url }}" target="_blank" rel="noopener"
               class="inline-flex items-center gap-1.5 px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                <iconify-icon icon="lucide:external-link" class="text-base"></iconify-icon>
                Open site
            </a>

            <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}">
                @csrf
                <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 border border-purple-300 text-purple-700 bg-white text-sm font-semibold rounded-lg hover:bg-purple-50 transition-colors">
                    <iconify-icon icon="lucide:rocket" class="text-base"></iconify-icon>
                    Deploy now
                </button>
            </form>

            <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                @csrf
                <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 border border-gray-300 text-gray-700 bg-white text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                    <iconify-icon icon="lucide:eraser" class="text-base"></iconify-icon>
                    Clear Drupal cache
                </button>
            </form>

            <form method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}">
                @csrf
                <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 border border-gray-300 text-gray-700 bg-white text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                    <iconify-icon icon="lucide:clock" class="text-base"></iconify-icon>
                    Run Drupal cron
                </button>
            </form>

            <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
               class="inline-flex items-center gap-1.5 px-4 py-2 border border-gray-300 text-gray-700 bg-white text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                <iconify-icon icon="lucide:file-text" class="text-base"></iconify-icon>
                View Drupal logs
            </a>

            <a href="{{ route('backups.index', [$site->slug, $env->slug]) }}"
               class="inline-flex items-center gap-1.5 px-4 py-2 border border-gray-300 text-gray-700 bg-white text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                <iconify-icon icon="lucide:archive" class="text-base"></iconify-icon>
                Backups
            </a>

            <a href="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
               class="inline-flex items-center gap-1.5 px-4 py-2 border border-gray-300 text-gray-700 bg-white text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                <iconify-icon icon="lucide:key-round" class="text-base"></iconify-icon>
                Environment variables
                @php $envCount = count($env->getEnvVarsDecrypted()); @endphp
                @if($envCount > 0)
                <span class="ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs bg-purple-100 text-purple-700 rounded-full">{{ $envCount }}</span>
                @endif
            </a>
        </div>

        {{-- Sync --}}
        @if(!$env->isProduction())
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h2 class="text-base font-semibold text-gray-900 mb-3">Sync from another environment</h2>
            @if(session('sync_warning'))
            <div class="mb-4 p-4 bg-yellow-50 border border-yellow-200 rounded-lg text-sm text-yellow-800">
                {{ session('sync_warning') }}
                <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" class="mt-3 flex gap-2">
                    @csrf
                    <input type="hidden" name="source" value="{{ session('sync_source') }}">
                    <input type="hidden" name="mode" value="{{ session('sync_mode', 'full') }}">
                    <input type="hidden" name="confirmed" value="1">
                    <button type="submit" class="px-4 py-2 bg-yellow-600 text-white text-sm rounded-lg hover:bg-yellow-700 font-medium">
                        I understand — proceed with sync
                    </button>
                </form>
            </div>
            @else
            <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" class="flex flex-wrap gap-3 items-center">
                @csrf
                <select name="source" class="rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                    @foreach($site->environments->where('slug', '!=', $env->slug) as $otherEnv)
                    <option value="{{ $otherEnv->slug }}">from {{ $otherEnv->name }}</option>
                    @endforeach
                </select>
                <select name="mode" class="rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                    <option value="full">code + database + files</option>
                    <option value="data">database + files only</option>
                    <option value="code">code (composer) only</option>
                </select>
                <button type="submit" class="px-4 py-2 border border-gray-300 text-gray-700 text-sm rounded-lg hover:bg-gray-50 font-medium">
                    Sync
                </button>
            </form>
            <p class="text-xs text-gray-500 mt-2">⚠ Syncing data from production may copy personal data to this environment.</p>
            @endif
        </div>
        @endif

        {{-- Recent actions --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-base font-semibold text-gray-900">Recent actions</h2>
            </div>
            @php $actions = $env->actions()->take(10)->get(); @endphp
            @forelse($actions as $a)
            <div class="py-3 border-b border-gray-50 last:border-0">
                <div class="flex items-center gap-3">
                    <div class="w-2 h-2 rounded-full flex-shrink-0
                        {{ $a->status === 'success' ? 'bg-green-500' : '' }}
                        {{ $a->status === 'failed' ? 'bg-red-500' : '' }}
                        {{ in_array($a->status, ['pending','running']) ? 'bg-blue-500 animate-pulse' : '' }}
                        {{ $a->status === 'cancelled' ? 'bg-gray-400' : '' }}
                    "></div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm text-gray-900 truncate">
                            <span class="inline-block px-1.5 py-0.5 mr-1 text-xs rounded bg-gray-100 text-gray-700 font-mono">{{ $a->type_label }}</span>
                            {{ $a->message }}
                        </p>
                        <p class="text-xs text-gray-400">
                            {{ $a->created_at->diffForHumans() }}
                            @if($a->duration_seconds) · {{ $a->duration_seconds }}s @endif
                            @if($a->user) · {{ $a->user->name }} @endif
                        </p>
                    </div>
                    <a href="{{ route('actions.show', [$site->slug, $a->id]) }}"
                       data-action-log-url="{{ route('actions.json', [$site->slug, $a->id]) }}"
                       class="text-xs text-purple-600 hover:underline whitespace-nowrap">View log</a>
                    @if(in_array($a->status, ['pending','running']))
                    <form method="POST" action="{{ route('actions.cancel', [$site->slug, $a->id]) }}"
                          onsubmit="return confirm('Cancel this action? Running operations will be stopped.')">
                        @csrf
                        <button type="submit" class="text-xs text-red-600 hover:text-red-800 font-medium whitespace-nowrap">Cancel</button>
                    </form>
                    @elseif($a->status === 'failed' && in_array($a->type, ['deploy','sync','cache_clear','cron']))
                    <form method="POST" action="{{ route('actions.retry', [$site->slug, $a->id]) }}">
                        @csrf
                        <button type="submit" class="text-xs text-purple-600 hover:text-purple-800 font-medium whitespace-nowrap">Retry</button>
                    </form>
                    @endif
                </div>
                @if(in_array($a->status, ['pending','running']) && $a->progress > 0)
                <div class="mt-2 ml-5 h-1.5 w-full bg-blue-100 rounded-full overflow-hidden">
                    <div class="h-1.5 bg-blue-600 rounded-full transition-all duration-500 ease-out" style="width: {{ $a->progress }}%"></div>
                </div>
                @endif
            </div>
            @empty
            <p class="text-sm text-gray-500">No actions yet.</p>
            @endforelse
        </div>

        {{-- Delete environment (non-production) --}}
        @if(!$env->isProduction())
        <div class="bg-white rounded-xl border border-red-200 p-5">
            <h3 class="text-sm font-semibold text-red-900 mb-2">Delete environment</h3>
            <form method="POST" action="{{ route('environments.destroy', [$site->slug, $env->slug]) }}"
                  onsubmit="return confirm('Delete this environment? This cannot be undone.')">
                @csrf
                @method('DELETE')
                <button type="submit" class="text-sm text-red-600 border border-red-300 rounded-lg px-4 py-2 hover:bg-red-50 font-medium transition-colors">
                    Delete {{ $env->name }} environment
                </button>
            </form>
        </div>
        @endif
    </div>

    @include('components.action-log-modal')
</x-app-layout>
