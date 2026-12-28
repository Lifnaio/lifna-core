@if ($queued->isNotEmpty())
    <x-card tone="accent" padding="p-5 sm:px-6" class="mb-3">
        <div class="flex flex-wrap items-start gap-4 sm:flex-nowrap sm:items-center">
            <div class="w-10 h-10 rounded-full bg-accent-soft flex items-center justify-center flex-shrink-0">
                <iconify-icon icon="lucide:rocket" class="text-accent-fg text-xl"></iconify-icon>
            </div>
            <div class="min-w-0 flex-1">
                <p class="font-semibold text-fg">{{ $queued->count() }} change{{ $queued->count() === 1 ? '' : 's' }} ready to deploy</p>
                <ul class="mt-1 space-y-0.5 text-xs text-fg-muted">
                    @foreach ($queued->take(5) as $deployment)
                        <li>
                            <code class="font-mono text-fg-muted">{{ substr($deployment->commit_hash ?? '', 0, 7) ?: 'no hash' }}</code>
                            {{ \Illuminate\Support\Str::limit($deployment->commit_message ?? $deployment->branch, 80) }}
                            <span class="text-fg-subtle">· {{ $deployment->created_at->diffForHumans() }}</span>
                        </li>
                    @endforeach
                    @if ($queued->count() > 5)
                        <li class="text-fg-subtle">…and {{ $queued->count() - 5 }} more.</li>
                    @endif
                </ul>
            </div>
            @can('deploy', $site)
                <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $env->slug]) }}" class="w-full pl-14 sm:w-auto sm:pl-0"
                    data-deploy-form>
                    @csrf
                    <x-button variant="primary" icon="lucide:rocket" :disabled="$deployInProgress ?? false">
                        {{ $deployInProgress ?? false ? 'Deploy in progress' : 'Deploy ' . ($queued->count() === 1 ? 'now' : $queued->count() . ' changes') }}
                    </x-button>
                </form>
            @endcan
        </div>
    </x-card>
@endif
