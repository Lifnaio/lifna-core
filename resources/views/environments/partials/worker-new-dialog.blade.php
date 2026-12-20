<dialog data-worker-dialog data-open-on-load="{{ $openNew ? 'true' : 'false' }}" aria-labelledby="worker-new-title"
    class="w-full max-w-3xl rounded-2xl bg-transparent p-0 backdrop:bg-slate-900/40 backdrop:backdrop-blur-sm">
    <div class="flex max-h-[90vh] flex-col overflow-hidden rounded-2xl bg-surface shadow-2xl">
        <div class="flex items-start justify-between gap-4 border-b border-line px-6 py-4">
            <div>
                <h2 id="worker-new-title" class="text-base font-semibold text-fg">Add a worker or scheduled job</h2>
                <p class="mt-1 text-sm text-fg-muted">Start from what Drupal needs, or set up your own.</p>
            </div>
            <button type="button" data-worker-dialog-close aria-label="Close" class="rounded-lg p-1.5 text-fg-subtle hover:bg-subtle hover:text-fg-muted">
                <iconify-icon icon="lucide:x" class="text-lg"></iconify-icon>
            </button>
        </div>

        <div class="space-y-6 overflow-y-auto px-6 py-5">
            <section>
                <h3 class="mb-2 text-sm font-medium text-fg-muted">Recommended for Drupal</h3>
                <ul class="divide-y divide-line rounded-lg border border-line">
                    @foreach ($drupalDefaults as $key => $default)
                        <li class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between" data-worker-default="{{ $key }}">
                            <div class="flex min-w-0 gap-3">
                                <iconify-icon icon="{{ $default['type'] === 'schedule' ? 'lucide:calendar-clock' : 'lucide:list-checks' }}"
                                    class="mt-0.5 text-lg text-accent-fg"></iconify-icon>
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold text-fg">{{ $default['name'] }}</p>
                                    <p class="text-xs text-fg-muted">{{ $default['hint'] }}</p>
                                    <code class="mt-1 block truncate font-mono text-xs text-fg-muted">
                                        @if ($default['schedule'])
                                            <span class="text-accent-fg">{{ $default['schedule'] }}</span>
                                        @endif
                                        {{ $default['command'] }}
                                    </code>
                                </div>
                            </div>
                            @if ($default['added'])
                                <span class="flex shrink-0 items-center gap-1 text-xs font-medium text-success-fg">
                                    <iconify-icon icon="lucide:check" class="text-sm"></iconify-icon> Added
                                </span>
                            @else
                                <form method="POST" action="{{ route('environments.workers.store', [$site->slug, $env->slug]) }}" class="shrink-0">
                                    @csrf
                                    <input type="hidden" name="form_id" value="default-{{ $key }}">
                                    <input type="hidden" name="name" value="{{ $default['name'] }}">
                                    <input type="hidden" name="type" value="{{ $default['type'] }}">
                                    <input type="hidden" name="command" value="{{ $default['command'] }}">
                                    <input type="hidden" name="schedule" value="{{ $default['schedule'] }}">
                                    <input type="hidden" name="sleep" value="{{ $default['sleep'] }}">
                                    <input type="hidden" name="processes" value="1">
                                    <input type="hidden" name="enabled" value="1">
                                    <x-button size="sm" icon="lucide:plus">Add</x-button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>

            <section>
                <h3 class="mb-3 text-sm font-medium text-fg-muted">Or set up your own</h3>
                @include('environments.partials.worker-form', ['worker' => null])
            </section>
        </div>
    </div>
</dialog>
