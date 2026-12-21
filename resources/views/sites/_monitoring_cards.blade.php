@php
    $logzio = $site->integrations->first(fn($integration) => $integration->provider === \App\Enums\IntegrationProvider::Logzio);
    $newRelicAvailable = \App\Enums\IntegrationProvider::NewRelic->isAvailable();
    $newRelic = $site->integrations->first(fn($integration) => $integration->provider === \App\Enums\IntegrationProvider::NewRelic);
    $firstEnv = $site->environments->sortBy(fn($env) => $env->type === 'production' ? 0 : 1)->first();
@endphp

<x-card id="logs" class="scroll-mt-6" title="Log shipping"
    subtitle="Send this site's Drupal logs to your own log service. Every environment ships, tagged with its name.">
    <x-slot:actions>
        @if ($logzio)
            <x-badge :tone="$logzio->enabled ? 'success' : 'neutral'" icon="lucide:scroll-text">{{ $logzio->enabled ? 'Logz.io' : 'Paused' }}</x-badge>
        @else
            <x-badge tone="neutral">Off</x-badge>
        @endif
    </x-slot:actions>

    <form method="POST" action="{{ route('sites.integrations.update', [$site->slug, 'logzio']) }}" class="space-y-4" data-integration="logzio">
        @csrf
        @method('PUT')
        <div class="flex items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white ring-1 ring-slate-200">
                <iconify-icon icon="lucide:scroll-text" class="text-lg text-purple-700"></iconify-icon>
            </span>
            <span class="min-w-0 text-sm">
                <span class="block font-medium text-slate-900">Logz.io</span>
                <span class="block text-xs text-slate-500">Drupal watchdog entries, with level, channel, page path and user ID. Client IPs and query strings are
                    never sent.</span>
            </span>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block sm:col-span-2">
                <span class="block text-xs font-medium text-slate-600 mb-1">Log shipping token</span>
                <input type="password" name="secret" autocomplete="off" spellcheck="false"
                    placeholder="{{ $logzio ? 'Saved ' . $logzio->maskedSecret() . ' · leave blank to keep' : 'Paste the token from Logz.io' }}"
                    class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono focus:border-purple-700 focus:ring-purple-700">
                <span class="block text-xs text-slate-500 mt-1">In Logz.io, open Settings, then Manage tokens, then Data shipping tokens.
                    <a href="{{ \App\Enums\IntegrationProvider::Logzio->docsUrl() }}" target="_blank" rel="noopener"
                        class="font-medium text-purple-700 hover:text-purple-900">Where to find it</a></span>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-slate-600 mb-1">Account region</span>
                <select name="region" class="w-full rounded-lg border-slate-300 shadow-sm text-sm focus:border-purple-700 focus:ring-purple-700">
                    @foreach (\App\Models\SiteIntegration::LOGZIO_REGIONS as $value => $region)
                        <option value="{{ $value }}" @selected(old('region', $logzio?->logzioRegion() ?? 'us') === $value)>{{ $region['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-slate-600 mb-1">Ship logs at or above</span>
                <select name="min_level" class="w-full rounded-lg border-slate-300 shadow-sm text-sm focus:border-purple-700 focus:ring-purple-700">
                    @foreach (['error' => 'Error', 'warning' => 'Warning (recommended)', 'notice' => 'Notice', 'info' => 'Info', 'debug' => 'Debug (noisy)'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('min_level', $logzio?->logzioMinLevel() ?? 'warning') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        @if ($errors->has('secret') && old('region'))
            <p class="text-xs text-red-600">{{ $errors->first('secret') }}</p>
        @endif

        @if ($logzio)
            <input type="hidden" name="enabled" value="0">
            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="enabled" value="1" @checked($logzio->enabled)
                    class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                Ship logs now
            </label>
        @endif

        <div class="flex flex-wrap items-center gap-2">
            <x-button variant="primary" size="sm">{{ $logzio ? 'Save Logz.io settings' : 'Connect Logz.io' }}</x-button>
            @if ($logzio)
                <x-button variant="secondary" size="sm" icon="lucide:send" type="submit"
                    formaction="{{ route('sites.integrations.test', [$site->slug, 'logzio']) }}" formmethod="POST" name="_method" value="POST">Send test
                    log</x-button>
                <x-button variant="ghost" size="sm" type="submit" formaction="{{ route('sites.integrations.destroy', [$site->slug, 'logzio']) }}"
                    name="_method" value="DELETE">Disconnect</x-button>
            @endif
        </div>
        @if ($logzio?->last_tested_at)
            <p @class([
                'text-xs',
                'text-emerald-700' => $logzio->last_test_ok,
                'text-red-600' => !$logzio->last_test_ok,
            ])>
                <iconify-icon icon="{{ $logzio->last_test_ok ? 'lucide:circle-check' : 'lucide:circle-alert' }}" class="align-[-2px]"></iconify-icon>
                {{ $logzio->last_test_message }} <span class="text-slate-400">{{ $logzio->last_tested_at->diffForHumans() }}</span>
            </p>
        @endif
        <p class="text-xs text-slate-500">Saving restarts this site's environments so the change takes effect.</p>
    </form>
</x-card>

<x-card id="performance" class="scroll-mt-6" title="Performance monitoring" :subtitle="$newRelicAvailable
    ? 'Response times and slowest pages are built in. Connect New Relic too if you want full request traces.'
    : 'Response times and slowest pages are built in.'">
    <x-slot:actions>
        @if ($newRelic && $newRelicAvailable)
            <x-badge :tone="$newRelic->enabled ? 'success' : 'neutral'" icon="lucide:activity">{{ $newRelic->enabled ? 'New Relic' : 'Paused' }}</x-badge>
        @elseif (config('lifna.performance.enabled'))
            <x-badge tone="success" icon="lucide:gauge">Built in</x-badge>
        @endif
    </x-slot:actions>

    <div class="space-y-4">
        @if (config('lifna.performance.enabled'))
            <div class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-center gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white ring-1 ring-slate-200">
                        <iconify-icon icon="lucide:gauge" class="text-lg text-purple-700"></iconify-icon>
                    </span>
                    <span class="min-w-0 text-sm">
                        <span class="block font-medium text-slate-900">Lifna performance <span class="ml-1 text-xs text-emerald-700">included</span></span>
                        <span class="block text-xs text-slate-500">Median and 95th percentile response times, server errors, memory and the slowest
                            pages for every environment.</span>
                    </span>
                </div>
                @if ($firstEnv)
                    <x-button variant="secondary" size="sm" icon="lucide:arrow-right" :href="route('environments.performance', [$site->slug, $firstEnv->slug])">View</x-button>
                @endif
            </div>
        @endif

        @if ($newRelicAvailable)
            <form method="POST" action="{{ route('sites.integrations.update', [$site->slug, 'newrelic']) }}"
                class="space-y-4 rounded-xl border border-slate-200 px-4 py-4" data-integration="newrelic">
                <div class="flex items-center gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-50 ring-1 ring-slate-200">
                        <iconify-icon icon="lucide:activity" class="text-lg text-slate-700"></iconify-icon>
                    </span>
                    <span class="min-w-0 text-sm">
                        <span class="block font-medium text-slate-900">New Relic <span class="ml-1 text-xs text-slate-500">optional, billed by New
                                Relic</span></span>
                        <span class="block text-xs text-slate-500">Turns on the New Relic PHP agent for Drupal transaction traces, slow queries and hooks. Each
                            environment
                            reports as its own app, for example “{{ $site->name }} ({{ $firstEnv?->name ?? 'main' }})”.</span>
                    </span>
                </div>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">License key</span>
                    <input type="password" name="secret" autocomplete="off" spellcheck="false"
                        placeholder="{{ $newRelic ? 'Saved ' . $newRelic->maskedSecret() . ' · leave blank to keep' : 'Paste your 40-character ingest license key' }}"
                        class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono focus:border-purple-700 focus:ring-purple-700">
                    <span class="block text-xs text-slate-500 mt-1">
                        <a href="{{ \App\Enums\IntegrationProvider::NewRelic->docsUrl() }}" target="_blank" rel="noopener"
                            class="font-medium text-purple-700 hover:text-purple-900">Where to find it</a></span>
                </label>
                @if ($errors->has('secret') && !old('region'))
                    <p class="text-xs text-red-600">{{ $errors->first('secret') }}</p>
                @endif
                @if ($newRelic)
                    <input type="hidden" name="enabled" value="0">
                    <label class="flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="enabled" value="1" @checked($newRelic->enabled)
                            class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        Report to New Relic now
                    </label>
                @endif
                <div class="flex flex-wrap items-center gap-2">
                    <x-button variant="primary" size="sm">{{ $newRelic ? 'Save New Relic settings' : 'Connect New Relic' }}</x-button>
                    @if ($newRelic)
                        <x-button variant="ghost" size="sm" type="submit"
                            formaction="{{ route('sites.integrations.destroy', [$site->slug, 'newrelic']) }}" name="_method"
                            value="DELETE">Disconnect</x-button>
                    @endif
                </div>
                <p class="text-xs text-slate-500">Saving restarts this site's environments. Data shows up in New Relic a few minutes after the next page view.
                </p>
                @csrf
                @method('PUT')
            </form>
        @endif
    </div>
</x-card>
