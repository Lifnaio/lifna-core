{{-- Shown once, straight after a token is made: the token, the command that uses it and the check that it worked. --}}
@php
    $baseUrl = rtrim(config('app.url'), '/');
    // The addresses the add-on accepts without --dev.
    $isTrustedBaseUrl = in_array($baseUrl, ['https://cloud.lifna.io', 'https://app.lifna.io', 'https://app.lifna.com'], true);
    $connectCommand =
        'ddev lifna connect --site=' .
        $newToken['site_slug'] .
        ' --environment=' .
        $newToken['environment_slug'] .
        ' --base-url=' .
        $baseUrl .
        ($isTrustedBaseUrl ? '' : ' --dev');
@endphp
<x-lifna::card title="Connect your project to {{ $environmentName }}" :level="2" data-new-token
    subtitle="The token exists, but nothing is connected until your project has used it.">
    <ol class="space-y-5 text-sm">
        <li class="flex gap-3">
            @include('sites.data.step', ['number' => 1, 'done' => false])
            <div class="min-w-0 flex-1">
                <p class="text-fg">Copy this token now; Lifna only shows it once. It expires {{ $newToken['expires_at'] }}.</p>
                <x-lifna::log-viewer class="mt-2" :log="$newToken['plain']" source="LIFNA_TOKEN" :compact="true" />
            </div>
        </li>
        <li class="flex gap-3">
            @include('sites.data.step', ['number' => 2, 'done' => false])
            <div class="min-w-0 flex-1">
                <p class="text-fg">Run this in your DDEV project and paste the token when it asks. The add-on keeps it in a file that Git ignores.</p>
                <x-lifna::log-viewer class="mt-2" :log="$connectCommand" source="Your DDEV project" :compact="true" />
            </div>
        </li>
        <li class="flex gap-3">
            @include('sites.data.step', ['number' => 3, 'done' => false])
            <div class="min-w-0 flex-1">
                <p class="text-fg">Check the connection.</p>
                <x-lifna::log-viewer class="mt-2" log="ddev lifna status" source="Your DDEV project" :compact="true" />
                @isset($newToken['id'])
                    <p class="mt-3 flex items-center gap-2 text-fg-muted" role="status" data-connection-wait
                        data-url="{{ route('sites.local-access-tokens.show', [$site->slug, $newToken['id']]) }}">
                        <iconify-icon icon="lucide:loader-circle" class="flex-shrink-0 text-base motion-safe:animate-spin" aria-hidden="true"></iconify-icon>
                        <span>Waiting for your project. This page updates by itself.</span>
                    </p>
                @endisset
            </div>
        </li>
    </ol>
</x-lifna::card>
@isset($newToken['id'])
    <x-poll-guard />
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        (() => {
            const waiting = document.querySelector('[data-connection-wait]');
            const check = async () => {
                try {
                    const response = await fetch(waiting.dataset.url, {
                        headers: {
                            Accept: 'application/json'
                        }
                    });
                    if (response.ok && (await response.json()).state !== 'unverified') return location.reload();
                } catch {
                    // A dropped connection is tried again below.
                }
                window.lifnaWhenAwake(check, 5000);
            };
            window.lifnaWhenAwake(check, 5000);
        })();
    </script>
@endisset
