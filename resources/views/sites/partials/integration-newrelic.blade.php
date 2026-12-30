            <form method="POST" action="{{ route('sites.integrations.update', [$site->slug, 'newrelic']) }}" class="space-y-4" data-integration="newrelic">
                <p class="text-fg-muted">Turns on the New Relic PHP agent. Each environment reports as its own app, for example
                    “{{ $site->name }} ({{ $site->environments->sortByDesc('is_primary')->first()?->name ?? 'main' }})”.</p>
                <label class="block">
                    <span class="block text-xs font-medium text-fg-muted mb-1">License key</span>
                    <x-lifna::input type="password" name="secret" autocomplete="off" spellcheck="false"
                        placeholder="{{ $newRelic ? 'Saved ' . $newRelic->maskedSecret() . ' · leave blank to keep' : 'Paste your 40-character ingest license key' }}"
                        class="font-mono" />
                    <span class="block text-xs text-fg-muted mt-1">
                        <a href="{{ \App\Enums\IntegrationProvider::NewRelic->docsUrl() }}" target="_blank" rel="noopener"
                            class="inline-block py-1 font-medium text-accent-fg hover:underline">Where to find it</a></span>
                </label>
                @if ($errors->has('secret') && !old('region'))
                    <p class="text-xs text-danger-fg">{{ $errors->first('secret') }}</p>
                @endif
                @if ($newRelic)
                    <input type="hidden" name="enabled" value="0">
                    <label class="flex items-center gap-2 text-sm text-fg-muted">
                        <input type="checkbox" name="enabled" value="1" @checked($newRelic->enabled)
                            class="rounded border-line-control text-accent-fg focus:ring-accent">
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
                <p class="text-xs text-fg-muted">Saving restarts this site's environments. Data shows up in New Relic a few minutes after the next page view.
                </p>
                @csrf
                @method('PUT')
            </form>
