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
            {{ $import['backsUp'] ? 'Taken first. Without one, nothing is changed. It goes back if Drupal doesn’t start.' : 'Not taken on this server. Make one yourself first.' }}
        </dd>
    </div>
</dl>
@if ($scrubbed)
    <p class="mt-3 text-sm text-fg-muted" data-push-scrubbed><strong class="font-medium text-fg">Don’t push back a copy you pulled from
            Production.</strong> Its email addresses and passwords were removed, and they would replace the real ones.</p>
@endif
<x-lifna::code-block language="In your project" class="mt-3">{{ $import['command'] }}</x-lifna::code-block>
<p class="mt-2 text-xs text-fg-muted">DDEV asks before it sends anything. Add <code class="font-mono">--skip-files</code> or <code
        class="font-mono">--skip-db</code> to send only one part.</p>
