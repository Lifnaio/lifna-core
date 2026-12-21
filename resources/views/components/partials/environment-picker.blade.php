@props(['environments', 'env' => null, 'all' => false, 'keep' => [], 'siteWide' => false, 'label' => 'Environment', 'note' => null])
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
<form method="GET" class="mb-5 flex flex-wrap items-end gap-x-4 gap-y-2 rounded-card border border-line bg-surface p-3" data-environment-picker>
    @foreach ($keep ?? [] as $keepName => $keepValue)
        <input type="hidden" name="{{ $keepName }}" value="{{ $keepValue }}">
    @endforeach
    <div class="w-full sm:w-64">
        <x-lifna::label for="environment-picker">{{ $label }}</x-lifna::label>
        <x-lifna::select id="environment-picker" name="env" data-auto-submit>
            @if ($all)
                <option value="all" @selected(!$env)>All environments</option>
            @endif
            @if ($siteWide)
                <option value="site" @selected(!$env)>Site-wide, every environment</option>
            @endif
            @foreach ($environments as $environment)
                <option value="{{ $environment->slug }}" @selected($env?->id === $environment->id)>{{ $name($environment) }}</option>
            @endforeach
        </x-lifna::select>
    </div>
    <x-lifna::button variant="secondary" type="submit" data-auto-submit-fallback>Show</x-lifna::button>
    <p class="flex min-h-9 flex-1 flex-wrap items-center gap-2 text-fg-muted">
        @if (!$env && $siteWide)
            <x-lifna::badge icon="lucide:layers">Site-wide</x-lifna::badge> {{ $note ?? 'Every environment gets these unless it sets its own.' }}
        @elseif (!$env)
            {{ $note ?? 'Showing every environment.' }}
        @elseif ($env->isProduction())
            <x-lifna::badge tone="warning" icon="lucide:globe">Live site</x-lifna::badge> {{ $note ?? 'Changes here reach your visitors.' }}
        @elseif ($env->type === 'preview')
            <x-lifna::badge tone="info" icon="lucide:git-pull-request">Preview</x-lifna::badge>
            {{ $note ?? 'Safe to change. A temporary copy for one branch.' }}
        @else
            <x-lifna::badge icon="lucide:flask-conical">Test</x-lifna::badge> {{ $note ?? 'Safe to change. Follows the ' . $env->branch . ' branch.' }}
        @endif
    </p>
</form>
@include('components.partials.auto-submit')
