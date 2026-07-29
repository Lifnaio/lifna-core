@if ($queued->isNotEmpty())
    <x-card tone="warning" padding="px-6 pb-5">
        <div class="flex flex-wrap items-start gap-4 sm:flex-nowrap">
            <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                <iconify-icon icon="lucide:hourglass" class="text-amber-700 text-xl"></iconify-icon>
            </div>
            <div class="flex-1">
                <p class="font-semibold text-slate-900">{{ $queued->count() }} change{{ $queued->count() === 1 ? '' : 's' }} ready to deploy</p>
                <ul class="mt-2 space-y-0.5 text-slate-600 text-xs">
                    @foreach ($queued->take(5) as $deployment)
                        <li>
                            <code class="font-mono text-slate-500">{{ substr($deployment->commit_hash ?? '', 0, 7) ?: 'no hash' }}</code>
                            {{ \Illuminate\Support\Str::limit($deployment->commit_message ?? $deployment->branch, 80) }}
                            <span class="text-slate-400">· {{ $deployment->created_at->diffForHumans() }}</span>
                        </li>
                    @endforeach
                    @if ($queued->count() > 5)
                        <li class="text-slate-400">…and {{ $queued->count() - 5 }} more.</li>
                    @endif
                </ul>
            </div>
            <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $env->slug]) }}"
                class="w-full pl-14 sm:w-auto sm:pl-0">
                @csrf
                <x-button variant="warning">Deploy {{ $queued->count() === 1 ? 'now' : $queued->count() . ' changes' }}</x-button>
            </form>
        </div>
    </x-card>
@endif
