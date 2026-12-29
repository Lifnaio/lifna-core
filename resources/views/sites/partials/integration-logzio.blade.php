    <form method="POST" action="{{ route('sites.integrations.update', [$site->slug, 'logzio']) }}" class="space-y-4" data-integration="logzio">
        @csrf
        @method('PUT')
        <p class="text-fg-muted">Sends Drupal log entries with their level, channel, page path and user ID. Client IPs and query strings are never sent.</p>
        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block sm:col-span-2">
                <span class="block text-xs font-medium text-fg-muted mb-1">Log shipping token</span>
                <x-lifna::input type="password" name="secret" autocomplete="off" spellcheck="false"
                    placeholder="{{ $logzio ? 'Saved ' . $logzio->maskedSecret() . ' · leave blank to keep' : 'Paste the token from Logz.io' }}"
                    class="font-mono" />
                <span class="block text-xs text-fg-muted mt-1">In Logz.io, open Settings, then Manage tokens, then Data shipping tokens.
                    <a href="{{ \App\Enums\IntegrationProvider::Logzio->docsUrl() }}" target="_blank" rel="noopener"
                        class="font-medium text-accent-fg hover:text-accent-fg">Where to find it</a></span>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-fg-muted mb-1">Account region</span>
                <x-lifna::select name="region">
                    @foreach (\App\Models\SiteIntegration::LOGZIO_REGIONS as $value => $region)
                        <option value="{{ $value }}" @selected(old('region', $logzio?->logzioRegion() ?? 'us') === $value)>{{ $region['label'] }}</option>
                    @endforeach
                </x-lifna::select>
            </label>
            <label class="block">
                <span class="block text-xs font-medium text-fg-muted mb-1">Ship logs at or above</span>
                <x-lifna::select name="min_level">
                    @foreach (['error' => 'Error', 'warning' => 'Warning (recommended)', 'notice' => 'Notice', 'info' => 'Info', 'debug' => 'Debug (noisy)'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('min_level', $logzio?->logzioMinLevel() ?? 'warning') === $value)>{{ $label }}</option>
                    @endforeach
                </x-lifna::select>
            </label>
        </div>
        @if ($errors->has('secret') && old('region'))
            <p class="text-xs text-danger-fg">{{ $errors->first('secret') }}</p>
        @endif

        @if ($logzio)
            <input type="hidden" name="enabled" value="0">
            <label class="flex items-center gap-2 text-sm text-fg-muted">
                <input type="checkbox" name="enabled" value="1" @checked($logzio->enabled)
                    class="rounded border-line-control text-accent-fg focus:ring-accent">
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
                'text-success-fg' => $logzio->last_test_ok,
                'text-danger-fg' => !$logzio->last_test_ok,
            ])>
                <iconify-icon icon="{{ $logzio->last_test_ok ? 'lucide:circle-check' : 'lucide:circle-alert' }}" class="align-[-2px]"></iconify-icon>
                {{ $logzio->last_test_message }} <span class="text-fg-subtle">{{ $logzio->last_tested_at->diffForHumans() }}</span>
            </p>
        @endif
        <p class="text-xs text-fg-muted">Saving restarts this site's environments so the change takes effect.</p>
    </form>
