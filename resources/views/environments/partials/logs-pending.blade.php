{{-- Stands in for a log that is read live from the server, then swaps itself for the log. --}}
@php
    $label = \App\Services\EnvironmentLogService::SOURCES[$source]['label'];
    $fragmentUrl = route('environments.drupal-logs', [
        $site->slug,
        $env->slug,
        'log' => $source === 'drupal' ? null : $source,
        'lines' => $source === 'drupal' ? null : $lines,
        'fragment' => 1,
    ]);
@endphp
<div data-log-pending data-url="{{ $fragmentUrl }}" aria-busy="true">
    <div data-log-pending-loading class="space-y-4">
        <p class="text-xs text-fg-muted">Reading the log live from the server. This usually takes a few seconds, and longer while a backup or deploy is
            running there.</p>
        <x-lifna::log-viewer state="loading" source="{{ $label }} log" />
    </div>
    <div data-log-pending-failed hidden>
        <x-lifna::alert tone="danger" title="Could not load the {{ $label }} log">
            <p>The server took too long to answer or could not be reached.</p>
            <x-lifna::button size="sm" variant="secondary" icon="lucide:refresh-cw" class="mt-3" data-log-pending-retry>Try again</x-lifna::button>
        </x-lifna::alert>
    </div>
    <noscript><a href="{{ $fragmentUrl }}" class="text-sm font-medium text-accent-fg hover:underline">Open the log</a></noscript>
</div>
<script>
    (() => {
        const holder = document.querySelector('[data-log-pending]');
        const loading = holder.querySelector('[data-log-pending-loading]');
        const failed = holder.querySelector('[data-log-pending-failed]');

        const load = async () => {
            loading.hidden = false;
            failed.hidden = true;
            holder.setAttribute('aria-busy', 'true');
            try {
                const response = await fetch(holder.dataset.url, {
                    cache: 'no-store',
                    headers: {
                        'Accept': 'text/html'
                    }
                });
                if (!response.ok) throw new Error('HTTP ' + response.status);
                holder.innerHTML = await response.text();
            } catch (error) {
                loading.hidden = true;
                failed.hidden = false;
            }
            holder.removeAttribute('aria-busy');
        };

        holder.querySelector('[data-log-pending-retry]').addEventListener('click', load);
        // Waits for the session guard, which wraps fetch further down the page.
        document.addEventListener('DOMContentLoaded', load);
    })();
</script>
