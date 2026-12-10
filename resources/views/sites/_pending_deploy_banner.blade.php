@props(['env', 'site'])
@php
    $queued = $env->queuedDeployments;
    $count = $queued->count();
    $changes = $count . ' ' . \Illuminate\Support\Str::plural('change', $count);
    $isProd = $env->isProduction();
    $isDeploying = $env->status === 'deploying';
    $headline = $isProd ? "{$changes} on {$env->branch} not yet live" : "{$changes} on {$env->branch} not yet on {$env->name}";
    $explainer = $isProd
        ? "Production deploys manually, so pushes to {$env->branch} wait here until you release them."
        : ucfirst($env->name) . " deploys manually, so pushes to {$env->branch} wait here until you release them.";
@endphp
<section data-pending-deploy="{{ $env->slug }}" aria-labelledby="pending-deploy-{{ $env->slug }}"
    class="overflow-hidden rounded-xl border border-purple-300 bg-white shadow-sm ring-4 ring-purple-100/70">
    <div class="flex flex-col gap-4 p-5 sm:flex-row sm:items-start">
        <div class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-full bg-purple-700 text-white">
            <iconify-icon icon="lucide:rocket" class="text-xl"></iconify-icon>
        </div>
        <div class="min-w-0 flex-1">
            <p class="text-xs font-semibold uppercase tracking-wide text-purple-700">Deploy ready · {{ $isProd ? 'Production' : $env->name }}</p>
            <h2 id="pending-deploy-{{ $env->slug }}" class="mt-0.5 text-base font-semibold text-slate-900">{{ $headline }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ $explainer }}</p>
            <ul class="mt-3 divide-y divide-slate-100 rounded-lg border border-slate-200 bg-slate-50/60">
                @foreach ($queued->reverse()->take(3) as $deployment)
                    @php
                        $commitUrl = $site->gitCommitUrl($deployment->commit_hash);
                        $prNumber = $deployment->pullRequestNumber();
                        $prUrl = $site->gitPullRequestUrl($prNumber);
                    @endphp
                    <li class="flex items-center gap-3 px-3 py-2 text-sm">
                        @if ($commitUrl)
                            <a href="{{ $commitUrl }}" target="_blank" rel="noopener"
                                class="font-mono text-xs text-purple-700 hover:underline">{{ substr($deployment->commit_hash, 0, 7) }}</a>
                        @else
                            <code class="font-mono text-xs text-slate-500">{{ substr($deployment->commit_hash ?? '', 0, 7) ?: '—' }}</code>
                        @endif
                        <span class="min-w-0 flex-1 truncate text-slate-800">{{ $deployment->commitSummary() }}</span>
                        @if ($prNumber)
                            @if ($prUrl)
                                <a href="{{ $prUrl }}" target="_blank" rel="noopener"
                                    class="inline-flex flex-shrink-0 items-center gap-1 text-xs font-medium text-purple-700 hover:underline">
                                    <iconify-icon icon="lucide:git-pull-request" class="text-xs"></iconify-icon>#{{ $prNumber }}
                                </a>
                            @else
                                <span class="flex-shrink-0 text-xs text-slate-500">#{{ $prNumber }}</span>
                            @endif
                        @endif
                        <span class="hidden flex-shrink-0 text-xs text-slate-400 sm:inline">{{ $deployment->created_at->diffForHumans() }}</span>
                    </li>
                @endforeach
                @if ($count > 3)
                    <li class="px-3 py-2 text-xs text-slate-500">
                        <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:underline">…and {{ $count - 3 }} more</a>
                    </li>
                @endif
            </ul>
        </div>
        <div class="flex flex-shrink-0 flex-col gap-2 sm:items-end">
            @can('deploy', $site)
                <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $env->slug]) }}" data-deploy-form>
                    @csrf
                    <x-button variant="primary" size="lg" :icon="$isDeploying ? 'lucide:loader-2' : 'lucide:rocket'" :disabled="$isDeploying">
                        {{ $isDeploying ? 'Deploying…' : 'Deploy now' }}
                    </x-button>
                </form>
            @endcan
            <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}"
                class="text-xs font-medium text-slate-500 hover:text-slate-800 hover:underline">
                Review {{ $env->name }}
            </a>
        </div>
    </div>
</section>
