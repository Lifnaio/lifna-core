{{--
    Provider → region → size picker shared by customers ordering a dedicated server and operators
    adding a shared Pod. Customers see Lifna's price; operators see what the provider charges.
--}}
@php
    $forAdmin = $mode === 'admin';
    $countries = ['DE' => 'Germany', 'FI' => 'Finland', 'US' => 'United States', 'SG' => 'Singapore', 'GB' => 'United Kingdom', 'NL' => 'Netherlands'];
    $firstAvailable = collect($providers)->filter(fn($p, $key) => isset($options[$key]))->keys()->first();
    // Connecting a server someone already runs is switched off for now; the backend still supports it.
    $allowConnect = $allowConnect ?? false;
    $selectedProvider = old('provider', $selectedProvider ?? ($firstAvailable ?? ($allowConnect ? 'manual' : null)));
    $priceKey = $forAdmin ? 'cost_pence' : 'price_pence';
    $jsOptions = collect($options)->map(
        fn($o) => [
            'regions' => collect($o['regions'])->mapWithKeys(fn($r) => [$r['name'] => $r['city']]),
            'sizes' => collect($o['sizes'])->mapWithKeys(
                fn($s) => [
                    $s['name'] => [
                        'label' => $s['label'],
                        'specs' => "{$s['cores']} vCPU · " . rtrim(rtrim(number_format($s['memory_gb'], 1), '0'), '.') . " GB · {$s['disk_gb']} GB",
                        'prices' => $s[$priceKey],
                        'breakdown' => $s[$forAdmin ? 'cost_breakdown' : 'price_breakdown'],
                    ],
                ],
            ),
        ],
    );
    $tile =
        'flex h-full items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 transition-colors hover:border-purple-300 peer-checked:border-purple-500 peer-checked:bg-purple-50/60 peer-checked:ring-1 peer-checked:ring-purple-500 peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500/40 peer-disabled:cursor-not-allowed peer-disabled:opacity-60 peer-disabled:hover:border-slate-200';
@endphp

<form method="POST" action="{{ $action }}" class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr),340px]" data-server-order
    data-mode="{{ $mode }}">
    @csrf
    @if (!empty($returnToSite))
        <input type="hidden" name="return_to" value="sites.create">
    @endif

    <div class="min-w-0 space-y-5">
        <x-card title="Where should it run?"
            subtitle="{{ $forAdmin ? 'Lifna creates the server at the provider and it joins the pool by itself.' : 'Lifna creates the server at the provider you pick and looks after it for you.' }}">
            <fieldset>
                <legend class="sr-only">Provider</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($providers as $key => $provider)
                        @php($orderable = isset($options[$key]))
                        <label class="relative block cursor-pointer" data-provider-option="{{ $key }}">
                            <input type="radio" name="provider" value="{{ $key }}" class="peer sr-only" @checked($selectedProvider === $key)
                                @disabled(!$orderable)>
                            <span class="{{ $tile }}">
                                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-100 text-purple-700">
                                    <iconify-icon class="text-lg" icon="{{ $provider['icon'] }}"></iconify-icon>
                                </span>
                                <span class="min-w-0 flex-1 pr-5">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-semibold text-slate-900">{{ $provider['label'] }}</span>
                                        @if (!$provider['available'])
                                            <x-badge class="!px-2 !py-0.5">Coming soon</x-badge>
                                        @endif
                                    </span>
                                    <span class="mt-1 block text-xs leading-relaxed text-slate-500">{{ $provider['blurb'] }}</span>
                                </span>
                            </span>
                            <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-purple-600 peer-checked:block"
                                icon="lucide:circle-check"></iconify-icon>
                        </label>
                    @endforeach
                    @if ($allowConnect)
                        <label class="relative block cursor-pointer" data-provider-option="manual">
                            <input type="radio" name="provider" value="manual" class="peer sr-only" @checked($selectedProvider === 'manual')>
                            <span class="{{ $tile }}">
                                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-700">
                                    <iconify-icon class="text-lg" icon="lucide:terminal"></iconify-icon>
                                </span>
                                <span class="min-w-0 flex-1 pr-5">
                                    <span class="text-sm font-semibold text-slate-900">{{ $forAdmin ? 'A server we already run' : 'Your own server' }}</span>
                                    <span class="mt-1 block text-xs leading-relaxed text-slate-500">Any Ubuntu 22.04 or 24.04 server with root access, from any
                                        provider. Connect it with one command.</span>
                                </span>
                            </span>
                            <iconify-icon class="pointer-events-none absolute right-3 top-3 hidden text-lg text-purple-600 peer-checked:block"
                                icon="lucide:circle-check"></iconify-icon>
                        </label>
                    @endif
                </div>
                @error('provider')
                    <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                @enderror
                @if ($catalogueError)
                    <x-alert tone="danger" title="The provider isn't reachable" class="mt-3">{{ $catalogueError }}</x-alert>
                @elseif ($forAdmin && $firstAvailable === null)
                    <p class="mt-3 text-xs text-slate-500">Set <code class="font-mono">LIFNA_HETZNER_API_TOKEN</code> or <code
                            class="font-mono">LIFNA_DIGITALOCEAN_API_TOKEN</code> to create servers from here.</p>
                @elseif (!$forAdmin && $firstAvailable === null)
                    <p class="mt-3 text-xs text-slate-500">Dedicated servers aren't available to order yet.</p>
                @endif
            </fieldset>
        </x-card>

        @foreach ($options as $key => $offer)
            @php($selectedLocation = old('location', $defaults[$key]['location'] ?? null))
            @php($selectedType = old('server_type', $defaults[$key]['server_type'] ?? null))
            <div class="space-y-5" data-provider-fields="{{ $key }}" @if ($selectedProvider !== $key) hidden @endif>
                <x-card title="Region" subtitle="Pick the one closest to most of your visitors.">
                    <fieldset>
                        <legend class="sr-only">Region</legend>
                        <div class="grid gap-3 sm:grid-cols-3">
                            @foreach ($offer['regions'] as $region)
                                <label class="relative block cursor-pointer">
                                    <input type="radio" data-name="location" value="{{ $region['name'] }}" class="peer sr-only" @checked($selectedLocation === $region['name'] || ($loop->first && !collect($offer['regions'])->contains('name', $selectedLocation)))>
                                    <span class="{{ $tile }} !items-center !p-3">
                                        <span
                                            class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-slate-100 font-mono text-[11px] font-semibold text-slate-600">{{ $region['country'] }}</span>
                                        <span class="min-w-0">
                                            <span class="block text-sm font-semibold text-slate-900">{{ $region['city'] }}</span>
                                            <span class="block text-xs text-slate-500">{{ $countries[$region['country']] ?? $region['country'] }} ·
                                                <span class="font-mono">{{ $region['name'] }}</span></span>
                                        </span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('location')
                            <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </fieldset>
                </x-card>

                <x-card title="Size" padding="p-0">
                    <x-slot:subtitle>{{ $forAdmin ? 'Prices are what the provider charges Lifna each month, daily backups included.' : 'One monthly price covering the server, daily backups and Lifna managing it for you. No setup fee.' }}</x-slot:subtitle>
                    <fieldset>
                        <legend class="sr-only">Size</legend>
                        <ul class="divide-y divide-slate-100">
                            @foreach ($offer['sizes'] as $size)
                                @php($memory = rtrim(rtrim(number_format($size['memory_gb'], 1), '0'), '.'))
                                <li>
                                    <label
                                        class="group flex cursor-pointer items-center gap-4 px-5 py-3 transition-colors hover:bg-slate-50 has-[:checked]:bg-purple-50/60 has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-50"
                                        data-size-option="{{ $size['name'] }}" data-prices='@json($size[$priceKey])'>
                                        <input type="radio" data-name="server_type" value="{{ $size['name'] }}"
                                            class="h-4 w-4 border-slate-300 text-purple-700 focus:ring-purple-600" @checked($selectedType === $size['name'])>
                                        <span
                                            class="w-16 flex-shrink-0 whitespace-nowrap font-mono text-sm font-semibold text-slate-900">{{ $size['label'] }}</span>
                                        <span class="min-w-0 flex-1">
                                            <span class="grid grid-cols-3 gap-2 text-sm text-slate-700 sm:max-w-sm">
                                                <span><strong class="font-semibold text-slate-900">{{ $size['cores'] }}</strong> vCPU</span>
                                                <span><strong class="font-semibold text-slate-900">{{ $memory }}</strong> GB RAM</span>
                                                <span><strong class="font-semibold text-slate-900">{{ $size['disk_gb'] }}</strong> GB disk</span>
                                            </span>
                                            <span class="mt-0.5 block text-xs text-slate-500">{{ $size['family'] }}</span>
                                        </span>
                                        <span class="text-right">
                                            <span class="block text-sm font-semibold text-slate-900" data-size-price></span>
                                            <span class="block text-xs text-slate-500" data-size-per>{{ $forAdmin ? 'per month' : 'per month, all in' }}</span>
                                        </span>
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                        @error('server_type')
                            <p class="px-5 pb-3 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </fieldset>
                </x-card>
            </div>
        @endforeach

        @if ($allowConnect)
            <div data-provider-fields="manual" @if ($selectedProvider !== 'manual') hidden @endif>
                <x-card title="How connecting works">
                    <ol class="space-y-4">
                        @foreach ([['Get a fresh server', 'Ubuntu 22.04 or 24.04 with root access, at any provider. 2 vCPU and 4 GB of memory is the smallest that runs Drupal well.'], ['Run one command', 'Lifna gives you a one-time install command. It installs Docker and the Lifna agent, and opens only the web ports.'], ['It shows up here', 'The agent connects out to Lifna, usually within a minute. Lifna never logs in to the server.']] as [$step, $detail])
                            <li class="flex gap-3">
                                <span
                                    class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-semibold text-purple-700">{{ $loop->iteration }}</span>
                                <div>
                                    <p class="text-sm font-semibold text-slate-900">{{ $step }}</p>
                                    <p class="mt-0.5 text-xs leading-relaxed text-slate-500">{{ $detail }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </x-card>
            </div>
        @endif

        <x-card title="Details">
            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <x-label for="name">Server name</x-label>
                    <x-input id="name" name="name" :value="old('name', $suggestedNames[old('pool', 'shared')] ?? '')" :placeholder="$suggestedNames['shared'] ?? 'Server 1'" maxlength="60" class="w-full"
                        data-suggested-names="{{ json_encode($suggestedNames ?? []) }}" />
                    <p class="mt-1 text-xs text-slate-500">Lifna picks the next free name. Change it if you like.</p>
                    @error('name')
                        <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>
                @if ($forAdmin)
                    <div>
                        <x-label for="pool">Role</x-label>
                        <select id="pool" name="pool" class="w-full rounded-lg border-slate-200 text-sm">
                            @foreach (\App\Models\Server::ROLES as $value => $label)
                                <option value="{{ $value }}" @selected(old('pool', 'shared') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-500">New sites go to the shared pool. A role keeps a Pod to production or to previews.</p>
                    </div>
                @elseif (!empty($agency) && $allowConnect)
                    <div data-provider-fields="manual">
                        <x-label for="owner">Belongs to</x-label>
                        <select id="owner" name="owner" class="w-full rounded-lg border-slate-200 text-sm">
                            <option value="me" @selected(old('owner') === 'me')>Me</option>
                            <option value="agency" @selected(old('owner', 'agency') === 'agency')>{{ $agency->name }} (all agency sites)</option>
                        </select>
                    </div>
                @endif
            </div>
        </x-card>
    </div>

    <aside class="min-w-0 space-y-5 lg:sticky lg:top-6">
        <x-card title="Summary">
            <dl class="space-y-2 text-sm">
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Provider</dt>
                    <dd class="text-right font-medium text-slate-900" data-summary-provider></dd>
                </div>
                <div class="flex items-center justify-between gap-3" data-summary-cloud>
                    <dt class="text-slate-500">Region</dt>
                    <dd class="text-right text-slate-900" data-summary-region></dd>
                </div>
                <div class="flex items-center justify-between gap-3" data-summary-cloud>
                    <dt class="text-slate-500">Size</dt>
                    <dd class="text-right text-slate-900"><span class="font-mono" data-summary-size></span> <span class="block text-xs text-slate-500"
                            data-summary-specs></span>
                    </dd>
                </div>
            </dl>

            <dl class="mt-4 space-y-1.5 border-t border-slate-100 pt-4 text-sm" data-summary-cloud data-summary-breakdown>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Server</dt>
                    <dd class="text-right tabular-nums text-slate-900" data-line="server"></dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Daily backups, kept 7 days</dt>
                    <dd class="text-right tabular-nums text-slate-900" data-line="backups"></dd>
                </div>
                @unless ($forAdmin)
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">Lifna management</dt>
                        <dd class="text-right tabular-nums text-slate-900" data-line="management"></dd>
                    </div>
                @endunless
            </dl>

            <div class="mt-4 rounded-lg bg-slate-50 px-4 py-3">
                <p class="text-xs font-medium uppercase tracking-wide text-slate-500" data-summary-cloud>Total</p>
                <p class="flex items-baseline gap-1">
                    <span class="text-2xl font-semibold tracking-tight text-slate-900" data-summary-price></span>
                    <span class="text-sm text-slate-500" data-summary-per>/ month</span>
                </p>
                <p class="mt-1 text-xs text-slate-500" data-summary-caption></p>
            </div>

            <div class="mt-5 space-y-2">
                <x-button variant="primary" class="w-full justify-center" :disabled="!$podsEnabled"><span data-submit-label>Continue</span></x-button>
                <x-button :href="$cancelUrl" variant="ghost" class="w-full justify-center">Cancel</x-button>
            </div>
            @if (!$forAdmin)
                <p class="mt-3 text-xs text-slate-500" data-summary-cloud>Lifna confirms each order before the server is created. You can cancel any time
                    before
                    then.</p>
            @endif
        </x-card>
    </aside>
</form>

<script>
    (() => {
        const form = document.querySelector('[data-server-order]');
        if (!form) return;
        const forAdmin = form.dataset.mode === 'admin';
        const options = @json($jsOptions);
        const providers = @json(collect($providers)->map(fn($p) => $p['label']));
        const money = (pence) => '£' + (pence % 100 === 0 ? (pence / 100).toFixed(0) : (pence / 100).toFixed(2));
        const nameInput = form.querySelector('#name');
        const poolSelect = form.querySelector('#pool');
        if (nameInput && poolSelect) {
            const suggested = JSON.parse(nameInput.dataset.suggestedNames || '{}');
            poolSelect.addEventListener('change', () => {
                if (Object.values(suggested).includes(nameInput.value.trim()) || nameInput.value.trim() === '') {
                    nameInput.value = suggested[poolSelect.value] ?? nameInput.value;
                }
            });
        }
        const text = (sel, value) => form.querySelectorAll(sel).forEach((el) => el.textContent = value);
        const copy = forAdmin ? {
            cloud: ['Create Pod', 'What the provider charges Lifna each month. Shared Pods carry no Lifna fee.'],
            manual: ['Get install command', 'Billed by whoever runs the server.'],
        } : {
            cloud: ['Order server',
                'Everything included: the server, daily backups kept for 7 days, monitoring, security updates and support. No setup fee, billed monthly by Lifna.'
            ],
            manual: ['Get install command', 'You pay your provider directly for the server.'],
        };

        const sync = () => {
            const provider = form.querySelector('input[name="provider"]:checked')?.value || 'manual';
            if (provider === 'manual' && !form.querySelector('input[name="provider"][value="manual"]')) {
                text('[data-summary-provider]', 'Pick a provider');
                form.querySelectorAll('[data-summary-cloud]').forEach((el) => el.hidden = true);
                text('[data-summary-price]', '—');
                return;
            }
            const isCloud = provider !== 'manual';
            form.querySelectorAll('[data-provider-fields]').forEach((el) => {
                const active = el.dataset.providerFields === provider;
                el.hidden = !active;
                el.querySelectorAll('input, select').forEach((input) => input.disabled = !active);
                // Each provider has its own region and size radios; only the shown set carries the field names.
                el.querySelectorAll('[data-name]').forEach((input) => active ? input.name = input.dataset.name : input.removeAttribute('name'));
            });
            form.querySelectorAll('[data-summary-cloud]').forEach((el) => el.hidden = !isCloud);
            text('[data-summary-provider]', isCloud ? providers[provider] : (forAdmin ? 'A server we run' : 'Your own server'));
            text('[data-submit-label]', copy[isCloud ? 'cloud' : 'manual'][0]);
            text('[data-summary-caption]', copy[isCloud ? 'cloud' : 'manual'][1]);

            if (!isCloud) {
                text('[data-summary-price]', forAdmin ? '—' : 'No server fee');
                text('[data-summary-per]', '');
                return;
            }

            const fields = form.querySelector(`[data-provider-fields="${provider}"]`);
            const region = fields.querySelector('input[name="location"]:checked')?.value;
            fields.querySelectorAll('[data-size-option]').forEach((label) => {
                const price = JSON.parse(label.dataset.prices || '{}')[region];
                const input = label.querySelector('input');
                input.disabled = price === undefined;
                if (input.disabled) input.checked = false;
                label.querySelector('[data-size-price]').textContent = price === undefined ? 'Not offered' : money(price);
                label.querySelector('[data-size-per]').hidden = price === undefined;
            });
            let size = fields.querySelector('input[name="server_type"]:checked');
            if (!size) {
                size = fields.querySelector('input[name="server_type"]:not(:disabled)');
                if (size) size.checked = true;
            }
            const sizeInfo = size ? options[provider].sizes[size.value] : null;
            text('[data-summary-region]', options[provider].regions[region] || '');
            text('[data-summary-size]', sizeInfo ? sizeInfo.label : 'Pick a size');
            text('[data-summary-specs]', sizeInfo ? sizeInfo.specs : '');
            text('[data-summary-price]', sizeInfo && sizeInfo.prices[region] !== undefined ? money(sizeInfo.prices[region]) : '—');
            const lines = sizeInfo ? sizeInfo.breakdown[region] : null;
            form.querySelectorAll('[data-line]').forEach((el) => el.textContent = lines ? money(lines[el.dataset.line]) : '—');
            text('[data-summary-per]', '/ month');
        };

        form.addEventListener('change', sync);
        sync();
    })();
</script>
