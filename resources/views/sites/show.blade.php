<x-app-layout :title="$site->name">
    @php
        $hasActiveAction = $site->actions()->whereIn('status', ['pending', 'running'])->exists();
    @endphp

    @if($hasActiveAction)
        <script>window.lifnaAutoRefreshSeconds = 2;</script>
    @endif

    <div class="space-y-6">

        {{-- Header --}}
        <div class="flex items-start justify-between">
            <div>
                <div class="flex items-center gap-3 mb-1">
                    <a href="{{ route('sites.index') }}" class="text-gray-400 hover:text-gray-600 text-sm">← Sites</a>
                </div>
                <h1 class="text-2xl font-bold text-gray-900">{{ $site->name }}</h1>
                <p class="text-sm text-gray-500 mt-0.5">
                    <a href="{{ $site->main_url }}" target="_blank" class="text-purple-600 hover:underline">{{ $site->main_url }}</a>
                </p>
            </div>
            <div class="flex items-center gap-2">
                @if($site->status === 'active' && $site->productionEnvironment)
                <a href="{{ $site->productionEnvironment->url }}" target="_blank" rel="noopener"
                   class="inline-flex items-center gap-1.5 px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                    <iconify-icon icon="lucide:external-link" class="text-base"></iconify-icon>
                    Open site
                </a>
                @endif
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold
                    {{ $site->status === 'active' ? 'bg-green-100 text-green-800' : '' }}
                    {{ $site->status === 'provisioning' ? 'bg-blue-100 text-blue-800' : '' }}
                    {{ $site->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                    {{ $site->status === 'billing_required' ? 'bg-yellow-100 text-yellow-800' : '' }}
                    {{ !in_array($site->status, ['active','provisioning','failed','billing_required']) ? 'bg-gray-100 text-gray-800' : '' }}
                ">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</span>
            </div>
        </div>

        {{-- Billing required warning --}}
        @if($site->billing_status !== 'active' && $site->custom_domain)
        <div class="flex items-center gap-3 p-4 bg-yellow-50 border border-yellow-200 rounded-xl text-sm text-yellow-800">
            <svg class="w-5 h-5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
            <span>Payment method required to activate your custom domain. <a href="{{ route('support.create', ['type' => 'billing_issue']) }}" class="underline">Contact support</a> or add a payment method.</span>
        </div>
        @endif

        {{-- Usage warning --}}
        @if($site->currentUsage?->over_limit)
        <div class="flex items-center gap-3 p-4 bg-red-50 border border-red-200 rounded-xl text-sm text-red-800">
            <span>⚠ This site has exceeded its usage limits. Please <a href="{{ route('support.create', ['type' => 'billing_issue', 'site_id' => $site->id]) }}" class="underline">contact support</a> to discuss an upgrade.</span>
        </div>
        @elseif($site->currentUsage?->hasAnyWarning())
        <div class="flex items-center gap-3 p-4 bg-yellow-50 border border-yellow-200 rounded-xl text-sm text-yellow-800">
            <span>⚠ This site is approaching its usage limits.</span>
        </div>
        @endif

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            {{-- Left: environments + actions --}}
            <div class="lg:col-span-2 space-y-6 min-w-0">
                {{-- Environments --}}
                <div class="bg-white rounded-xl border border-gray-200 p-6 min-w-0">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-base font-semibold text-gray-900">Environments</h2>
                    </div>

                    @php
                        $envs = $site->environments;

                        // Group children by source_environment_id; null = root (production)
                        $childrenBySource = $envs->groupBy('source_environment_id');

                        $badgeFor = fn ($e) => match ($e->type) {
                            'production'  => 'PROD',
                            'development' => 'DEV',
                            'preview'     => 'PREVIEW',
                            default       => strtoupper($e->type),
                        };

                        // Walk the tree starting from envs that have no source (typically production)
                        $renderTree = function ($parentId, $depth) use (&$renderTree, $childrenBySource, $site, $badgeFor) {
                            $kids = $childrenBySource->get($parentId, collect())->sortBy(fn ($e) => [
                                ['production' => 0, 'development' => 1, 'preview' => 2][$e->type] ?? 9,
                                $e->name,
                            ]);
                            $out = '';
                            foreach ($kids as $env) {
                                $out .= view('sites._env_row', [
                                    'env'   => $env,
                                    'site'  => $site,
                                    'depth' => $depth,
                                    'badge' => $badgeFor($env),
                                ])->render();
                                $out .= $renderTree($env->id, $depth + 1);
                            }
                            return $out;
                        };
                    @endphp

                    @if($envs->isEmpty())
                    <p class="text-sm text-gray-500">No environments yet.</p>
                    @else
                    <div class="space-y-2">
                        {!! $renderTree(null, 0) !!}
                    </div>
                    @endif

                    {{-- Create develop environment --}}
                    @if(!$site->environments->where('type', 'development')->first())
                    <div class="mt-4 pt-4 border-t border-gray-100">
                        <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                            @csrf
                            <button type="submit" class="w-full flex items-center justify-center gap-2 py-2.5 border-2 border-dashed border-gray-300 rounded-lg text-sm text-gray-600 hover:border-purple-400 hover:text-purple-600 transition-colors">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                                Create develop/test environment
                            </button>
                        </form>
                    </div>
                    @endif

                    {{-- Create preview environment --}}
                    @if($site->canAddPreviewEnvironment())
                    <div class="mt-3">
                        <details class="group">
                            <summary class="cursor-pointer text-sm text-purple-600 hover:text-purple-800 font-medium flex items-center gap-1">
                                <svg class="w-4 h-4 group-open:rotate-90 transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                                Create preview environment ({{ $site->preview_env_count }}/{{ config('lifna.max_preview_environments') }})
                            </summary>
                            <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}" class="mt-3 flex gap-3">
                                @csrf
                                <input type="text" name="branch" placeholder="feature/my-branch" required
                                       list="lifna-branches-{{ $site->slug }}"
                                       class="flex-1 rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                                @if(!empty($branches))
                                <datalist id="lifna-branches-{{ $site->slug }}">
                                    @foreach($branches as $branch)
                                    <option value="{{ $branch }}"></option>
                                    @endforeach
                                </datalist>
                                @endif
                                <select name="source" class="rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                                    @foreach($site->environments as $sourceEnv)
                                    <option value="{{ $sourceEnv->slug }}">from {{ $sourceEnv->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="px-4 py-2 bg-purple-600 text-white text-sm rounded-lg hover:bg-purple-700 font-medium">
                                    Create
                                </button>
                            </form>
                        </details>
                    </div>
                    @endif
                </div>

                {{-- Activity (all action types across all environments) --}}
                <div class="bg-white rounded-xl border border-gray-200 p-6 min-w-0">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-base font-semibold text-gray-900">Activity</h2>
                    </div>
                    @php
                        $recentActions = $site->actions()->with('environment', 'user')->take(15)->get();
                        $typeColors = [
                            'deploy'         => 'bg-purple-100 text-purple-800',
                            'sync'           => 'bg-blue-100 text-blue-800',
                            'cache_clear'    => 'bg-cyan-100 text-cyan-800',
                            'cron'           => 'bg-emerald-100 text-emerald-800',
                            'backup'         => 'bg-amber-100 text-amber-800',
                            'restore'        => 'bg-orange-100 text-orange-800',
                            'env_var_change' => 'bg-rose-100 text-rose-800',
                            'provision'      => 'bg-indigo-100 text-indigo-800',
                        ];
                    @endphp
                    @forelse($recentActions as $a)
                    <div class="flex items-center gap-3 py-2 border-b border-gray-50 last:border-0">
                        <div class="w-2 h-2 rounded-full flex-shrink-0
                            {{ $a->status === 'success' ? 'bg-green-500' : '' }}
                            {{ $a->status === 'failed' ? 'bg-red-500' : '' }}
                            {{ in_array($a->status, ['pending','running']) ? 'bg-blue-500 animate-pulse' : '' }}
                            {{ $a->status === 'cancelled' ? 'bg-gray-400' : '' }}
                        "></div>

                        <span class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold rounded uppercase tracking-wide flex-shrink-0 {{ $typeColors[$a->type] ?? 'bg-gray-100 text-gray-700' }}">
                            {{ $a->type_label }}
                        </span>

                        @if($a->environment)
                        <span class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-mono rounded flex-shrink-0 bg-gray-100 text-gray-700">
                            {{ $a->environment->name }}
                        </span>
                        @endif

                        <div class="flex-1 min-w-0">
                            <p class="text-sm text-gray-900 truncate">{{ $a->message }}</p>
                            @if(in_array($a->status, ['pending','running']) && $a->progress > 0)
                            <div class="mt-1.5 flex items-center gap-2">
                                <div class="h-1.5 flex-1 bg-blue-100 rounded-full overflow-hidden">
                                    <div class="h-1.5 bg-blue-600 rounded-full transition-all duration-500 ease-out" style="width: {{ $a->progress }}%"></div>
                                </div>
                                <span class="text-[10px] font-semibold text-blue-700 tabular-nums w-8 text-right">{{ $a->progress }}%</span>
                            </div>
                            @else
                            <p class="text-xs text-gray-400">
                                {{ $a->created_at->diffForHumans() }}
                                @if($a->duration_seconds) · {{ $a->duration_seconds }}s @endif
                                @if($a->user) · {{ $a->user->name }} @endif
                            </p>
                            @endif
                        </div>

                        <a href="{{ route('actions.show', [$site->slug, $a->id]) }}"
                           data-action-log-url="{{ route('actions.json', [$site->slug, $a->id]) }}"
                           class="text-xs text-purple-600 hover:underline whitespace-nowrap flex-shrink-0">View log</a>
                    </div>
                    @empty
                    <p class="text-sm text-gray-500">No activity yet.</p>
                    @endforelse
                </div>
            </div>

            {{-- Right: info + quick actions --}}
            <div class="space-y-4">
                {{-- Site info --}}
                <div class="bg-white rounded-xl border border-gray-200 p-5">
                    <h3 class="text-sm font-semibold text-gray-900 mb-3">Site info</h3>
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Type</dt>
                            <dd class="font-medium text-gray-900">{{ ucfirst($site->type) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-gray-500">PHP</dt>
                            <dd class="font-medium text-gray-900">{{ $site->php_version }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Billing</dt>
                            <dd class="font-medium text-gray-900">{{ ucfirst($site->billing_status) }}</dd>
                        </div>
                        @if($site->isInTrialPeriod() && $site->billing_status === 'free')
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Trial ends</dt>
                            <dd class="font-medium text-gray-900">{{ $site->trial_ends_at?->format('d M Y') }}</dd>
                        </div>
                        @endif
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Auto updates</dt>
                            <dd class="font-medium text-gray-900">{{ $site->auto_security_updates ? 'Enabled' : 'Disabled' }}</dd>
                        </div>
                    </dl>
                </div>

                {{-- Custom domain --}}
                <div class="bg-white rounded-xl border border-gray-200 p-5">
                    <h3 class="text-sm font-semibold text-gray-900 mb-3">Custom domain</h3>
                    @if($site->custom_domain)
                    <div class="flex items-center gap-2 mb-3">
                        <code class="text-sm bg-gray-100 px-2 py-1 rounded">{{ $site->custom_domain }}</code>
                        @if(!$site->custom_domain_verified)
                        <span class="text-xs bg-yellow-100 text-yellow-800 px-2 py-0.5 rounded-full">Unverified</span>
                        @endif
                    </div>
                    @if(!$site->custom_domain_verified)
                    <div class="text-xs text-gray-500 space-y-1">
                        <p>Add this DNS record to your domain:</p>
                        <code class="block bg-gray-50 border border-gray-200 p-2 rounded text-xs">
                            CNAME {{ $site->custom_domain }} → {{ $site->slug }}.lifna.io
                        </code>
                    </div>
                    @endif
                    @else
                    <p class="text-sm text-gray-500 mb-3">No custom domain yet. Add one when ready to go live.</p>
                    <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="flex gap-2">
                        @csrf
                        <input type="text" name="custom_domain" placeholder="www.example.com" required
                               class="flex-1 rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-xs">
                        <button type="submit" class="px-3 py-1.5 bg-purple-600 text-white text-xs rounded-lg hover:bg-purple-700 font-medium whitespace-nowrap">
                            Add domain
                        </button>
                    </form>
                    <p class="text-xs text-gray-400 mt-2">Adding a domain activates billing at £25/month.</p>
                    @endif
                </div>

                {{-- Quick links --}}
                <div class="bg-white rounded-xl border border-gray-200 p-5">
                    <h3 class="text-sm font-semibold text-gray-900 mb-3">Quick links</h3>
                    <nav class="space-y-1">
<a href="{{ route('security-updates.index', $site->slug) }}" class="flex items-center gap-2 text-sm text-gray-600 hover:text-purple-700 py-1">
                            <iconify-icon icon="lucide:shield-check" class="text-base"></iconify-icon> Security updates
                        </a>
                        <a href="{{ route('exports.create', $site->slug) }}" class="flex items-center gap-2 text-sm text-gray-600 hover:text-purple-700 py-1">
                            <iconify-icon icon="lucide:download" class="text-base"></iconify-icon> Download for DDEV
                        </a>
                        <a href="{{ route('support.create', ['type' => 'general', 'site_id' => $site->id]) }}" class="flex items-center gap-2 text-sm text-gray-600 hover:text-purple-700 py-1">
                            <iconify-icon icon="lucide:message-circle" class="text-base"></iconify-icon> Get support
                        </a>
                    </nav>
                </div>

                {{-- Danger zone --}}
                <div class="bg-white rounded-xl border border-red-200 p-5">
                    <h3 class="text-sm font-semibold text-red-900 mb-3">Danger zone</h3>
                    <form method="POST" action="{{ route('sites.destroy', $site->slug) }}"
                          onsubmit="return confirm('Delete this site? This immediately removes the container, volume, and database record. This cannot be undone.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="w-full text-sm text-red-600 border border-red-300 rounded-lg py-2 hover:bg-red-50 transition-colors font-medium">
                            Delete this site
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    @include('components.action-log-modal')
</x-app-layout>
