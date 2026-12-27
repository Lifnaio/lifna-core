                            <div>
                                @if ($dedicatedServers->isNotEmpty())
                                    <fieldset>
                                        <legend class="mb-1 text-sm font-medium text-fg">Server</legend>
                                        <div class="divide-y divide-line overflow-hidden rounded-card border border-line">
                                            @foreach ($dedicatedServers as $server)
                                                @php
                                                    $ready = $server->canHostNewSites();
                                                    $githubReady = in_array($server->id, $githubReadyServerIds, true);
                                                    $serverDetail = implode(
                                                        ' · ',
                                                        array_filter([
                                                            $server->provider === 'manual'
                                                                ? 'Your own server'
                                                                : $server->providerLabel() . ', billed through Lifna',
                                                            $server->provider_server_type,
                                                            $server->provider_location,
                                                            trans_choice(
                                                                '{0} no sites yet|{1} 1 environment|[2,*] :count environments',
                                                                $server->environments_count,
                                                            ),
                                                        ]),
                                                    );
                                                @endphp
                                                <label
                                                    class="flex cursor-pointer items-start gap-3 px-4 py-3 hover:bg-subtle has-[:checked]:bg-subtle has-[:disabled]:cursor-not-allowed has-[:disabled]:hover:bg-surface"
                                                    data-server-option="{{ $server->slug }}">
                                                    <input type="radio" name="server_id" value="{{ $server->id }}"
                                                        class="mt-0.5 h-4 w-4 rounded-full border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25"
                                                        @checked($selectedServer === $server->id) data-ready="{{ $ready ? '1' : '0' }}"
                                                        data-github-ready="{{ $githubReady ? '1' : '0' }}" data-server-name="{{ $server->name }}"
                                                        data-server-cost="{{ $server->monthly_price_pence ? '£' . number_format($server->monthly_price_pence / 100, 2) . ' a month for the server' : ($server->provider === 'manual' ? 'billed by its provider' : '') }}"
                                                        @disabled(!$ready || ($selectedStarter === 'github' && !$githubReady))>
                                                    <span class="min-w-0 flex-1">
                                                        <span
                                                            class="block font-mono text-xs font-medium {{ $ready ? 'text-fg' : 'text-fg-muted' }}">{{ $server->name }}</span>
                                                        <span class="flex items-center gap-1.5 text-xs text-fg-muted">
                                                            @if ($server->provider !== 'manual')
                                                                <x-lifna::brand-logo :brand="$server->provider" size="xs" />
                                                            @endif
                                                            {{ $serverDetail }}
                                                        </span>
                                                        @if ($usageLine = $server->usageSummary())
                                                            <span class="block text-xs text-fg-muted" data-server-capacity>{{ $usageLine }}</span>
                                                        @endif
                                                        @if ($ready && max($server->usagePercent('memory') ?? 0, $server->usagePercent('disk') ?? 0) >= 85)
                                                            <span class="block text-xs font-medium text-warning-fg" data-server-nearly-full>Nearly full. Pick
                                                                another server, or make this one
                                                                bigger first.</span>
                                                        @endif
                                                        @unless ($ready)
                                                            <span class="block text-xs font-medium text-warning-fg"
                                                                data-server-blocker>{{ $server->newSiteBlocker() }}</span>
                                                        @endunless
                                                        @if ($ready && !$githubReady)
                                                            <span
                                                                class="{{ $selectedStarter === 'github' ? '' : 'hidden' }} block text-xs font-medium text-warning-fg"
                                                                data-github-unready>Needs a Pod agent update before it can host sites from GitHub.</span>
                                                        @endif
                                                    </span>
                                                    <x-server-state :server="$server" class="justify-end" />
                                                </label>
                                            @endforeach
                                        </div>
                                        @error('server_id')
                                            <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                                        @enderror
                                    </fieldset>
                                    @if ($stagingServers->whereNotIn('id', $dedicatedServers->count() === 1 ? $dedicatedServers->modelKeys() : [])->isNotEmpty())
                                        <label class="mt-4 block" data-staging-server>
                                            <span class="mb-1 block text-sm font-medium text-fg">Staging and previews</span>
                                            <x-lifna::select name="staging_server_id">
                                                <option value="">Same server as the live site</option>
                                                @foreach ($stagingServers as $server)
                                                    <option value="{{ $server->id }}" @selected((int) old('staging_server_id') === $server->id) @disabled(!$server->canHostNewSites())>
                                                        {{ $server->name . ($server->canHostNewSites() ? '' : ' (not ready)') }}</option>
                                                @endforeach
                                            </x-lifna::select>
                                            <span class="mt-1 block text-xs text-fg-muted">A second server keeps test copies from using the live site’s memory.
                                                You can
                                                change this later.</span>
                                            @error('staging_server_id')
                                                <span class="mt-1 block text-sm text-danger-fg">{{ $message }}</span>
                                            @enderror
                                        </label>
                                    @endif
                                    <p class="mt-3 text-sm text-fg-muted">Need another? <x-lifna::link :href="route('servers.create', ['return_to' => 'sites.create'])" data-save-site-draft>Add a
                                            server</x-lifna::link></p>
                                @else
                                    <p class="text-sm text-fg-muted" data-no-servers>
                                        {{ !empty($hasPreviewServers) ? 'Your servers are kept for previews and staging, and a new site needs one for its live copy.' : 'You have no servers yet.' }}
                                        Add one, which Lifna creates and sets up for you, then come back and pick it here.</p>
                                    @if ($podsEnabled)
                                        <x-lifna::button class="mt-3" variant="secondary" icon="lucide:server-cog" :href="route('servers.create', ['return_to' => 'sites.create'])" data-save-site-draft>Add
                                            a server</x-lifna::button>
                                    @endif
                                    @error('server_id')
                                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                                    @enderror
                                @endif
                            </div>
