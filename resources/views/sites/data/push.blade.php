{{-- What a push replaces and what protects it. The same words on DDEV and on Import. --}}
<dl class="space-y-1.5 text-sm">
    <div class="flex gap-2">
        <dt class="w-24 flex-shrink-0 text-fg-muted">Goes to</dt>
        <dd class="min-w-0 font-medium text-fg" data-push-target="{{ $selectedEnvironment->slug }}">{{ $site->name }}, {{ $environmentName }}</dd>
    </div>
    <div class="flex gap-2">
        <dt class="w-24 flex-shrink-0 text-fg-muted">Replaces</dt>
        <dd class="min-w-0 text-fg">Its database and public files. Code is not touched.</dd>
    </div>
    <div class="flex gap-2">
        <dt class="w-24 flex-shrink-0 text-fg-muted">Backup</dt>
        <dd class="min-w-0 text-fg">
            Taken and checked first. Without one, nothing is changed. If the import fails, it goes back.
            <span class="block text-fg-muted" data-last-backup>
                {{ $import['lastBackup'] ? 'The latest checked one before that is from ' . $import['lastBackup']->created_at->format('j M Y, H:i') . '.' : 'There is no earlier checked one yet.' }}
                <x-lifna::link :href="route('sites.backups', [$site->slug, 'env' => $selectedEnvironment->slug])">See backups</x-lifna::link>
            </span>
        </dd>
    </div>
</dl>
@if ($import['servesVisitors'])
    <x-lifna::alert tone="warning" :live="false" class="mt-4" title="This site is live" data-live-warning>
        Visitors may see errors or missing images while the data is replaced, so choose a quiet time. Anything added to the site since you made your copy,
        such as orders, accounts and comments, is lost.
    </x-lifna::alert>
@endif
@if ($scrubbed)
    <p class="mt-3 text-sm text-fg-muted" data-push-scrubbed><strong class="font-medium text-fg">Don’t push back a copy you pulled from
            Production.</strong> Its email addresses and passwords were removed, and they would replace the real ones.</p>
@endif
@if ($import['recoveryProblem'])
    <x-lifna::alert tone="danger" :live="false" class="mt-4" title="Uploads are off" data-no-recovery>{{ $import['recoveryProblem'] }}</x-lifna::alert>
@else
    <x-lifna::code-block language="In your project" class="mt-3">{{ $import['command'] }}</x-lifna::code-block>
    <p class="mt-2 text-xs text-fg-muted">DDEV asks before it sends anything. Add <code class="font-mono">--skip-files</code> or <code
            class="font-mono">--skip-db</code> to send only one part.</p>
@endif
