@props(['environments', 'env' => null, 'all' => false, 'keep' => [], 'siteWide' => false, 'label' => 'Environment', 'note' => null, 'edits' => false])
{{--
    The one environment selector every environment-specific page of a site shares. It is a plain GET form, so the
    choice travels in the address (?env=) and the site navigation carries it to the next page. Pages where saving
    changes the environment pass edits, and only those warn about visitors.
--}}
@php
    $labels = ['production' => 'Production', 'development' => 'Test', 'preview' => 'Preview'];
    $name = fn($environment) => ($labels[$environment->type] ?? ucfirst($environment->type)) .
        ($environment->type === 'production' ? '' : ': ' . $environment->name);
    [$scopeIcon, $scope, $scopeNote] = match (true) {
        !$env && $siteWide => ['lucide:layers', 'Site-wide', 'Every environment gets these unless it sets its own.'],
        !$env => ['lucide:layers', null, null],
        $env->isProduction() => ['lucide:globe', 'Live site', $edits ? 'Changes here reach your visitors.' : null],
        $env->type === 'preview' => ['lucide:git-pull-request', 'Preview', 'A temporary copy for one branch.'],
        $env->type === 'update' => ['lucide:shield-check', 'Security update', 'A temporary copy for testing.'],
        default => ['lucide:flask-conical', 'Test', 'Follows the ' . $env->branch . ' branch.'],
    };
    $scopeNote = $note ?? $scopeNote;
@endphp
<form method="GET" class="mb-5 flex flex-wrap items-center gap-x-3 gap-y-2" data-environment-picker
    data-scope="{{ $env?->type ?? ($siteWide ? 'site' : 'all') }}">
    @foreach ($keep ?? [] as $keepName => $keepValue)
        <input type="hidden" name="{{ $keepName }}" value="{{ $keepValue }}">
    @endforeach
    <label for="environment-picker" class="text-sm font-medium text-fg-muted">{{ $label }}</label>
    <div class="min-w-0 flex-1 basis-48 sm:max-w-72">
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
    @if ($scope)
        <p class="flex items-center gap-1.5 text-sm text-fg-muted max-sm:basis-full" data-environment-scope>
            <iconify-icon icon="{{ $scopeIcon }}" aria-hidden="true"></iconify-icon>
            <span><span class="text-fg">{{ $scope }}</span>{{ $scopeNote ? ' · ' . $scopeNote : '' }}</span>
        </p>
    @endif
</form>
@include('components.partials.auto-submit')
