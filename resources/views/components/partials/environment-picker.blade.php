@props(['environments', 'env' => null, 'all' => false])
{{--
    The one environment selector every environment-specific page of a site shares. It is a plain GET form, so the
    choice travels in the address (?env=) and the site navigation carries it to the next page. Production is first
    and is marked as the live site, so it is never mistaken for a test or preview environment.
--}}
@php
    $labels = ['production' => 'Production', 'development' => 'Test', 'preview' => 'Preview'];
    $name = fn($environment) => ($labels[$environment->type] ?? ucfirst($environment->type)) .
        ($environment->type === 'production' ? '' : ': ' . $environment->name);
@endphp
<form method="GET" class="mb-6 rounded-card border border-line bg-surface p-4 shadow-surface" data-environment-picker>
    <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-0 flex-1 basis-56">
            <x-lifna::label for="environment-picker">Environment</x-lifna::label>
            <x-lifna::select id="environment-picker" name="env" data-auto-submit class="mt-1">
                @if ($all)
                    <option value="" @selected(!$env)>All environments</option>
                @endif
                @foreach ($environments as $environment)
                    <option value="{{ $environment->slug }}" @selected($env?->id === $environment->id)>{{ $name($environment) }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <x-lifna::button variant="secondary" type="submit" data-auto-submit-fallback>Show</x-lifna::button>
    </div>
    <p class="mt-3 flex flex-wrap items-center gap-2 text-sm text-fg-muted">
        @if (!$env)
            <x-lifna::badge>All</x-lifna::badge> Showing every environment of this site.
        @elseif ($env->isProduction())
            <x-lifna::badge tone="warning" icon="lucide:globe">Live site</x-lifna::badge> Changes here reach your visitors.
        @elseif ($env->type === 'preview')
            <x-lifna::badge tone="info" icon="lucide:git-pull-request">Preview</x-lifna::badge> A temporary copy for one branch. Safe to try things.
        @else
            <x-lifna::badge tone="info" icon="lucide:flask-conical">Test</x-lifna::badge> Not seen by visitors. Safe to try things.
        @endif
    </p>
</form>
@once
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        // With scripts on, choosing an environment applies at once and the Show button is not needed.
        document.querySelectorAll('[data-auto-submit-fallback]').forEach(button => button.hidden = true);
        document.addEventListener('change', event => {
            if (event.target.matches('[data-auto-submit]')) event.target.form.submit();
        });
    </script>
@endonce
