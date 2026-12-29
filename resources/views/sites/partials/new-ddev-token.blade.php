{{-- Shown once, straight after a token is made: the token itself and the command that uses it. --}}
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
<x-lifna::alert tone="success" title="Token created for {{ $newToken['scope'] ?? $newToken['site_slug'] . '/' . $newToken['environment_slug'] }}" data-new-token>
    <p>Copy this token now; Lifna only shows it once. It expires {{ $newToken['expires_at'] }}.</p>
    <x-lifna::log-viewer class="mt-3" :log="$newToken['plain']" source="LIFNA_TOKEN" :compact="true" />
    <p class="mt-3">Run this in your DDEV project and paste the token when it asks:</p>
    <x-lifna::log-viewer class="mt-2" :log="$connectCommand" source="Your DDEV project" :compact="true" />
</x-lifna::alert>
