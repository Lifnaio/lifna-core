@php $sourceEnvironments = $environments->where('id', '!=', $env->id); @endphp
<div class="max-w-3xl space-y-6">
    <section aria-labelledby="copy-data-h">
        <x-lifna::card id="copy-data" class="scroll-mt-6">
            <h2 id="copy-data-h" class="text-sm font-semibold text-fg">Copy into {{ $env->label() }}</h2>
            <p class="mb-4 mt-0.5 text-sm text-fg-muted">Bring in code, database or files from another environment.</p>
            @if (filled($syncWarning))
                <x-lifna::alert tone="warning" :live="false" class="mb-4">
                    {{ $syncWarning }}
                    <x-slot:actions>
                        <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}">
                            @csrf
                            <input type="hidden" name="source" value="{{ $syncSource }}">
                            <input type="hidden" name="mode" value="{{ $syncMode }}">
                            <input type="hidden" name="confirmed" value="1">
                            <x-lifna::button size="sm" variant="warning" type="submit">I understand, copy it</x-lifna::button>
                        </form>
                    </x-slot:actions>
                </x-lifna::alert>
            @endif
            @if ($sourceEnvironments->isEmpty())
                <p class="text-fg-muted">There is no other environment to copy from yet. <x-lifna::link :href="route('sites.environments', $site->slug)">Add one</x-lifna::link></p>
            @else
                <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" @class(['hidden' => filled($syncWarning), 'space-y-4'])>
                    @csrf
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-lifna::label for="sync-source">Copy from</x-lifna::label>
                            <x-lifna::select id="sync-source" name="source">
                                @foreach ($sourceEnvironments as $other)
                                    <option value="{{ $other->slug }}">{{ $other->label() }}</option>
                                @endforeach
                            </x-lifna::select>
                        </div>
                        <div>
                            <x-lifna::label for="sync-mode">What to copy</x-lifna::label>
                            <x-lifna::select id="sync-mode" name="mode">
                                <option value="full">Code, database and files</option>
                                <option value="data">Database and files only</option>
                                <option value="code">Code (Composer) only</option>
                            </x-lifna::select>
                        </div>
                    </div>
                    <p class="text-xs text-fg-muted">
                        @if ($env->isProduction())
                            Copying into Production can overwrite live code, the database or files. Check the source first.
                        @else
                            This replaces what {{ $env->label() }} has now. Lifna removes personal data after copying from Production.
                        @endif
                    </p>
                    <div class="flex justify-end">
                        <x-lifna::button type="submit" icon="lucide:copy"
                            :disabled="$hasActiveAction">{{ $hasActiveAction ? 'Working…' : 'Copy into ' . $env->label() }}</x-lifna::button>
                    </div>
                </form>
            @endif
        </x-lifna::card>
    </section>

    @include('environments.partials.tool-tile', [
        'id' => 'database',
        'icon' => 'lucide:database',
        'title' => 'Database console',
        'summary' => 'Run SQL on ' . ($env->isProduction() ? 'the live' : $env->label() . '\'s own') . ' database',
        'opens' => ['data-lifna-open' => 'database-dialog'],
    ])

    @unless ($env->isProduction())
        <div class="flex flex-col gap-3 rounded-card border border-line bg-surface p-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8"
            data-environment-sanitize>
            <div class="min-w-0">
                <h2 class="text-sm font-semibold text-fg">Remove personal data</h2>
                <p class="mt-0.5 text-sm text-fg-muted">Scrubs emails, passwords and other personal data from {{ $env->label() }}'s database. This can't be undone.
                </p>
            </div>
            <x-lifna::button size="sm" variant="secondary" type="button" class="shrink-0" onclick="openConfirmModal('sanitize-env')">Remove personal
                data…</x-lifna::button>
        </div>
    @endunless

    <x-lifna::card title="Backups and local development" :level="2" padding="px-3 pb-3">
        <ul class="text-sm">
            @foreach ([['Backups and restore', 'lucide:archive', route('sites.backups', [$site->slug, 'env' => $env->slug])], ['Work locally with DDEV', 'lucide:laptop', route('exports.create', [$site->slug, 'tab' => 'ddev', 'env' => $env->slug])], ['Export ' . $env->label(), 'lucide:download', route('exports.create', [$site->slug, 'tab' => 'export', 'env' => $env->slug])]] as [$linkLabel, $linkIcon, $linkUrl])
                <li><a href="{{ $linkUrl }}"
                        class="flex min-h-9 items-center gap-2 rounded-control px-2 text-fg hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent"><iconify-icon
                            icon="{{ $linkIcon }}" class="text-fg-muted" aria-hidden="true"></iconify-icon>{{ $linkLabel }}</a></li>
            @endforeach
        </ul>
    </x-lifna::card>
</div>
