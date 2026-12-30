{{--
    Provider → region → size picker shared by customers ordering a dedicated server and operators
    adding a shared Pod. Customers see Lifna's price; operators see what the provider charges.
--}}
@php
    $forAdmin = $mode === 'admin';
    $countries = [
        'DE' => 'Germany',
        'FI' => 'Finland',
        'US' => 'United States',
        'SG' => 'Singapore',
        'GB' => 'United Kingdom',
        'NL' => 'Netherlands',
        'FR' => 'France',
        'PL' => 'Poland',
        'CA' => 'Canada',
        'AU' => 'Australia',
        'IN' => 'India',
        'IT' => 'Italy',
    ];
    $firstAvailable = collect($providers)->filter(fn($p, $key) => isset($options[$key]))->keys()->first();
    $allowConnect = $allowConnect ?? false;
    $selectedProvider = old('provider', $selectedProvider ?? null);
    // An old link or bookmark can name a provider that is no longer offered here.
    if (!isset($options[$selectedProvider]) && !($allowConnect && $selectedProvider === 'manual')) {
        $selectedProvider = $firstAvailable ?? ($allowConnect ? 'manual' : null);
    }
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
    // Customers say what they will run and get a size picked for them. Operators pick from the list.
    $profiles = $profiles ?? [];
    $selectedProfile = array_key_exists((string) old('sites_for'), $profiles) ? old('sites_for') : \App\Services\Infrastructure\ServerSizeGuide::DEFAULT;
    $tile =
        'flex h-full items-start gap-3 rounded-control border border-line-control bg-surface p-3 transition-colors hover:border-fg-subtle peer-checked:border-fg peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-accent';
    // A provider can be picked only when this install can create servers there. Everything else is listed apart, saying why.
    $simulated = \App\Services\Demo\DemoMode::enabled();
    $offered = collect($providers)->filter(fn($p, $key) => isset($options[$key]));
    $notOffered = collect($providers)
        ->reject(fn($p, $key) => isset($options[$key]))
        ->map(
            fn($p, $key) => [
                'brand' => $key,
                'label' => $p['label'],
                'badge' => $p['available'] ? 'Not reachable' : ($simulated ? 'Off in this demo' : 'Coming soon'),
                'note' => match (true) {
                    $p['available'] => 'Its sizes and prices could not be loaded just now.',
                    $simulated => 'Supported by Lifna. A demo never contacts a provider, so it cannot be picked here.',
                    default => 'Not switched on for this install yet.',
                },
            ],
        )
        ->values();
    $manualLabel = $forAdmin ? 'A server we already run' : ($simulated ? 'A demo server' : 'Your own server');
    $manualNote = $simulated
        ? 'Simulated in this demo: no machine is contacted. It joins at once.'
        : 'Any Ubuntu 22.04 or 24.04 server with root access, from any provider. Connect it with one command.';
    // With one provider there is nothing to choose, so the form goes straight to what the server is for.
    $onlyProvider = !$forAdmin && !$allowConnect && $offered->count() === 1 ? $offered->keys()->first() : null;
    $canSubmit = $podsEnabled && ($allowConnect || $offered->isNotEmpty());
    $startsManual = $selectedProvider === 'manual' || $selectedProvider === null;
    $orderNote = empty($planCoversManagement)
        ? 'The server, daily backups kept for 7 days and the Lifna fee. Billed monthly by Lifna, no setup fee.'
        : 'The server, its IP address and daily backups kept for 7 days, at what the provider charges Lifna, tax included. Billed monthly by Lifna, no setup fee.';
@endphp

<form method="POST" action="{{ $action }}" class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr),340px]" data-server-order
    data-mode="{{ $mode }}">
    @csrf
    @if (!empty($returnToSite))
        <input type="hidden" name="return_to" value="sites.create">
    @endif

    <div class="min-w-0 space-y-5">
        @if ($onlyProvider)
            <input type="hidden" name="provider" value="{{ $onlyProvider }}" data-provider-option="{{ $onlyProvider }}">
            @error('provider')
                <x-alert tone="danger" title="This server can't be ordered">{{ $message }}</x-alert>
            @enderror
        @else
            <x-card :level="2" title="Where should it run?" :subtitle="$forAdmin
                ? 'Lifna creates the server at the provider and it joins the pool by itself.'
                : ($offered->isEmpty()
                    ? null
                    : 'Lifna creates the server and it joins your workspace by itself.')">
                <fieldset>
                    <legend class="sr-only">Provider</legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($offered as $key => $provider)
                            <x-lifna::choice-card name="provider" :value="$key" :brand="$key" :label="$provider['label']" :description="$provider['blurb']" :checked="$selectedProvider === $key"
                                data-provider-option="{{ $key }}" />
                        @endforeach
                        @if ($allowConnect)
                            <x-lifna::choice-card name="provider" value="manual" icon="lucide:terminal" :label="$manualLabel" :description="$manualNote" :checked="$selectedProvider === 'manual'"
                                data-provider-option="manual" />
                        @endif
                    </div>
                    @error('provider')
                        <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                    @if ($catalogueError)
                        <x-alert tone="danger" title="The provider isn't reachable" class="mt-3">{{ $catalogueError }}</x-alert>
                    @elseif ($forAdmin && $firstAvailable === null)
                        <p class="mt-3 text-xs text-fg-muted">Set <code class="font-mono">LIFNA_HETZNER_API_TOKEN</code>, <code
                                class="font-mono">LIFNA_DIGITALOCEAN_API_TOKEN</code> or the <code class="font-mono">LIFNA_OVHCLOUD_*</code> settings to create
                            servers from here.</p>
                    @elseif (!$forAdmin && $firstAvailable === null && !$allowConnect)
                        <p class="mt-3 text-xs text-fg-muted">Servers can't be ordered at the moment. Please try again later, or contact support.</p>
                    @endif
                </fieldset>
                @if ($notOffered->isNotEmpty())
                    <h3 class="mt-5 text-xs font-medium text-fg-muted">Not available to pick</h3>
                    <ul class="mt-2 divide-y divide-line rounded-control border border-line" data-providers-unavailable>
                        @foreach ($notOffered as $row)
                            <li class="flex items-start gap-3 px-3 py-2.5" data-provider-option="{{ $row['brand'] }}">
                                <x-lifna::brand-logo :brand="$row['brand']" size="md" class="mt-0.5" />
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-fg">{{ $row['label'] }}</p>
                                    <p class="text-xs text-fg-muted">{{ $row['note'] }}</p>
                                </div>
                                <x-lifna::badge>{{ $row['badge'] }}</x-lifna::badge>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        @endif

        @if ($profiles !== [] && $offered->isNotEmpty())
            <div data-size-guide @if ($startsManual) hidden @endif>
                <x-card :level="2" title="What will you run on it?"
                    subtitle="We pick a size to suit. It is a starting point, and you can move up a size later.">
                    <fieldset>
                        <legend class="sr-only">What will you run on it?</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            @foreach ($profiles as $value => $profile)
                                <div class="rounded-card border border-line p-3 has-[:checked]:border-fg" data-size-profile="{{ $value }}">
                                    <x-lifna::radio name="sites_for" :value="$value" :id="'sites-for-' . $value" :label="$profile['label']" :description="$profile['description']"
                                        :checked="$selectedProfile === $value" />
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                </x-card>
            </div>
        @endif

        @foreach ($options as $key => $offer)
            @php($selectedLocation = old('location', $defaults[$key]['location'] ?? null))
            @php($selectedType = old('server_type', $defaults[$key]['server_type'] ?? null))
            <div class="space-y-5" data-provider-fields="{{ $key }}" @if ($selectedProvider !== $key) hidden @endif>
                <x-card :level="2" title="Region" subtitle="Pick the one closest to most of your visitors.">
                    <fieldset>
                        <legend class="sr-only">Region</legend>
                        <div class="grid gap-3 sm:grid-cols-3">
                            @foreach ($offer['regions'] as $region)
                                <label class="relative block cursor-pointer">
                                    <input type="radio" data-name="location" value="{{ $region['name'] }}" class="peer sr-only" @checked($selectedLocation === $region['name'] || ($loop->first && !collect($offer['regions'])->contains('name', $selectedLocation)))>
                                    <span class="{{ $tile }} !items-center !p-3">
                                        <span
                                            class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-control bg-subtle font-mono text-2xs font-semibold text-fg-muted">{{ $region['country'] }}</span>
                                        <span class="min-w-0">
                                            <span class="block text-sm font-semibold text-fg">{{ $region['city'] }}</span>
                                            <span class="block text-xs text-fg-muted">{{ $countries[$region['country']] ?? $region['country'] }} ·
                                                <span class="font-mono">{{ $region['name'] }}</span></span>
                                        </span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('location')
                            <p class="mt-2 text-sm text-danger-fg">{{ $message }}</p>
                        @enderror
                    </fieldset>
                </x-card>

                <x-card :level="2" title="Size" padding="p-0">
                    <x-slot:subtitle>{{ $forAdmin ? 'Prices are what the provider charges Lifna each month, with daily backups, the IP address and tax.' : (!empty($planCoversManagement) ? 'What the provider charges Lifna for the server, its IP address and daily backups, tax included. Managing it is part of your Lifna plan.' : 'One monthly price covering the server, daily backups and Lifna managing it for you. No setup fee.') }}</x-slot:subtitle>
                    @if ($profiles !== [])
                        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 px-5 pb-4" data-recommended-size>
                            <div>
                                <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-fg"><span data-chosen-specs></span>
                                    <x-lifna::badge tone="success" data-chosen-badge>Recommended</x-lifna::badge>
                                </p>
                                <p class="mt-0.5 text-xs text-fg-muted" data-chosen-name></p>
                            </div>
                            <p class="text-sm text-fg-muted"><span class="font-mono text-lg text-fg" data-chosen-price></span> a month</p>
                        </div>
                    @endif
                    <details class="group/sizes" @if ($profiles === [] || $errors->has('server_type') || old('server_type')) open @endif>
                        <summary
                            class="{{ $profiles === [] ? 'hidden' : '' }} cursor-pointer border-t border-line px-5 py-3 text-sm font-medium text-fg underline-offset-4 hover:underline">
                            Choose a different size</summary>
                        <fieldset>
                            <legend class="sr-only">Size</legend>
                            <ul class="divide-y divide-line">
                                @foreach ($offer['sizes'] as $size)
                                    @php($memory = rtrim(rtrim(number_format($size['memory_gb'], 1), '0'), '.'))
                                    <li>
                                        <label
                                            class="group flex cursor-pointer items-center gap-4 px-5 py-3 transition-colors hover:bg-subtle has-[:checked]:bg-subtle has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-50"
                                            data-size-option="{{ $size['name'] }}" data-prices='@json($size[$priceKey])'>
                                            <input type="radio" data-name="server_type" value="{{ $size['name'] }}"
                                                class="h-4 w-4 border-line-control bg-surface text-fg focus:ring-2 focus:ring-accent/25"
                                                @checked($selectedType === $size['name'])>
                                            <span
                                                class="w-16 flex-shrink-0 whitespace-nowrap font-mono text-sm font-semibold text-fg">{{ $size['label'] }}</span>
                                            <span class="min-w-0 flex-1">
                                                <span class="grid grid-cols-3 gap-2 text-sm text-fg-muted sm:max-w-sm">
                                                    <span><strong class="font-semibold text-fg">{{ $size['cores'] }}</strong> vCPU</span>
                                                    <span><strong class="font-semibold text-fg">{{ $memory }}</strong> GB RAM</span>
                                                    <span><strong class="font-semibold text-fg">{{ $size['disk_gb'] }}</strong> GB disk</span>
                                                </span>
                                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $size['family'] }}<span class="font-medium text-success-fg"
                                                        data-size-recommended hidden> · Recommended</span></span>
                                            </span>
                                            <span class="text-right">
                                                <span class="block text-sm font-semibold text-fg" data-size-price></span>
                                                <span class="block text-xs text-fg-muted"
                                                    data-size-per>{{ $forAdmin ? 'per month' : 'per month, all in' }}</span>
                                            </span>
                                        </label>
                                    </li>
                                @endforeach
                            </ul>
                            @error('server_type')
                                <p class="px-5 pb-3 text-sm text-danger-fg">{{ $message }}</p>
                            @enderror
                        </fieldset>
                    </details>
                </x-card>
            </div>
        @endforeach

        @if ($allowConnect && !$simulated)
            <div data-provider-fields="manual" @if ($selectedProvider !== 'manual') hidden @endif>
                <x-card :level="2" title="How connecting works">
                    <ol class="space-y-4">
                        @foreach ([['Get a fresh server', 'Ubuntu 22.04 or 24.04 with root access, at any provider. 2 vCPU and 4 GB of memory is the smallest that runs Drupal well.'], ['Run one command', 'Lifna gives you a one-time install command. It installs Docker and the Lifna agent, and opens only the web ports.'], ['It shows up here', 'The agent connects out to Lifna, usually within a minute. Lifna never logs in to the server.']] as [$step, $detail])
                            <li class="flex gap-3">
                                <span
                                    class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full border border-line-strong text-xs font-semibold text-fg-muted">{{ $loop->iteration }}</span>
                                <div>
                                    <p class="text-sm font-semibold text-fg">{{ $step }}</p>
                                    <p class="mt-0.5 text-xs leading-relaxed text-fg-muted">{{ $detail }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </x-card>
            </div>
        @endif

        <x-card :level="2" title="Name">
            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <x-label for="name">Server name</x-label>
                    <x-input id="name" :value="$suggestedNames[old('pool', 'shared')] ?? ''" readonly class="w-full cursor-default bg-subtle font-mono text-fg-muted focus:ring-0"
                        data-suggested-names="{{ json_encode($suggestedNames ?? []) }}" />
                    <p class="mt-1 text-xs text-fg-muted">Set by Lifna{{ $forAdmin ? ' from the role' : '' }}. It can't be changed.</p>
                    @error('name')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>
                @if ($forAdmin)
                    <div>
                        <x-label for="pool">Role</x-label>
                        <x-lifna::select id="pool" name="pool">
                            @foreach (\App\Models\Server::ROLES as $value => $label)
                                <option value="{{ $value }}" @selected(old('pool', 'shared') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                        <p class="mt-1 text-xs text-fg-muted">New sites go to the shared pool. A role keeps a Pod to production or to previews.</p>
                    </div>
                @elseif (!empty($agency) && $allowConnect)
                    <div data-provider-fields="manual">
                        <x-label for="owner">Belongs to</x-label>
                        <x-lifna::select id="owner" name="owner">
                            <option value="me" @selected(old('owner') === 'me')>Me</option>
                            <option value="agency" @selected(old('owner', 'agency') === 'agency')>{{ $agency->name }} (all agency sites)</option>
                        </x-lifna::select>
                    </div>
                @endif
            </div>
        </x-card>
    </div>

    <aside class="min-w-0 space-y-5 lg:sticky lg:top-6">
        <x-card :level="2" title="Summary">
            <dl class="space-y-2 text-sm">
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-fg-muted">Provider</dt>
                    <dd class="text-right font-medium text-fg" data-summary-provider></dd>
                </div>
                <div class="flex items-center justify-between gap-3" data-summary-cloud @if ($startsManual) hidden @endif>
                    <dt class="text-fg-muted">Region</dt>
                    <dd class="text-right text-fg" data-summary-region></dd>
                </div>
                <div class="flex items-center justify-between gap-3" data-summary-cloud @if ($startsManual) hidden @endif>
                    <dt class="text-fg-muted">Size</dt>
                    <dd class="text-right text-fg"><span class="font-mono" data-summary-size></span> <span class="block text-xs text-fg-muted"
                            data-summary-specs></span>
                    </dd>
                </div>
            </dl>

            <dl class="mt-4 space-y-1.5 border-t border-line pt-4 text-sm" data-summary-cloud data-summary-breakdown
                @if ($startsManual) hidden @endif>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-fg-muted">Server</dt>
                    <dd class="text-right tabular-nums text-fg" data-line="server"></dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-fg-muted">Daily backups, kept 7 days</dt>
                    <dd class="text-right tabular-nums text-fg" data-line="backups"></dd>
                </div>
                @unless ($forAdmin)
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-fg-muted">Lifna management</dt>
                        <dd class="text-right tabular-nums text-fg" @if (empty($planCoversManagement)) data-line="management" @endif>
                            {{ !empty($planCoversManagement) ? 'In your plan' : '' }}</dd>
                    </div>
                @endunless
            </dl>

            <div class="mt-4 rounded-control bg-subtle px-4 py-3">
                <p class="text-xs text-fg-muted" data-summary-cloud @if ($startsManual) hidden @endif>Total</p>
                <p class="flex items-baseline gap-1">
                    <span class="font-mono text-xl text-fg" data-summary-price></span>
                    <span class="text-sm text-fg-muted" data-summary-per>/ month</span>
                </p>
                <p class="mt-1 text-xs text-fg-muted" data-summary-caption></p>
            </div>

            <div class="mt-5 space-y-2">
                <x-button variant="primary" class="w-full justify-center" :disabled="!$canSubmit"><span data-submit-label>Continue</span></x-button>
                <x-button :href="$cancelUrl" variant="ghost" class="w-full justify-center">Cancel</x-button>
            </div>
            @if (!$forAdmin)
                <p class="mt-3 text-xs text-fg-muted" data-summary-cloud @if ($startsManual) hidden @endif>
                    {{ config('lifna.dedicated.auto_create_limit_pence') > 0 ? 'Your server is usually ready within a few minutes. Lifna confirms larger orders first.' : 'Lifna confirms each order before the server is created. You can cancel any time before then.' }}
                    {{ !empty($onTrial) ? 'Your trial covers the Lifna plan, not the server, which is charged from the day it is created.' : '' }}
                </p>
            @endif
        </x-card>
        @unless ($forAdmin)
            <x-card :level="2" title="Who does what" data-server-responsibilities>
                <dl class="space-y-3 text-sm">
                    <div>
                        <dt class="font-medium text-fg">Lifna</dt>
                        <dd class="text-fg-muted">Sets the server up for Drupal, deploys your code, runs backups, watches health and capacity, and prepares
                            security
                            updates for you to approve.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">The provider</dt>
                        <dd class="text-fg-muted">Runs the machine, its network and its disks. A server Lifna creates is billed through Lifna at the provider's
                            price{{ !empty($planCoversManagement) ? '' : ' plus a Lifna fee' }}{{ $allowConnect && !$simulated ? '; your own server is billed to you by its provider' : '' }}.
                        </dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">You</dt>
                        <dd class="text-fg-muted">Your code, your content and who has access. Several sites can share one server.</dd>
                    </div>
                </dl>
            </x-card>
        @endunless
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
                nameInput.value = suggested[poolSelect.value] ?? nameInput.value;
            });
        }
        const text = (sel, value) => form.querySelectorAll(sel).forEach((el) => el.textContent = value);
        const copy = forAdmin ? {
            cloud: ['Create Pod', 'What the provider charges Lifna each month. Shared Pods carry no Lifna fee.'],
            manual: ['Get install command', 'Billed by whoever runs the server.'],
        } : {
            cloud: ['Order server', @json($orderNote)],
            manual: ['Get install command', 'You pay your provider directly for the server.'],
        };

        const recommendations = @json($recommendations ?? (object) []);
        // The size follows the answer above until someone picks one themselves.
        let sizeChosenByHand = @json(old('server_type') !== null);

        const sync = () => {
            const provider = form.querySelector('input[name="provider"]:checked, input[name="provider"][type="hidden"]')?.value || 'manual';
            if (provider === 'manual' && !form.querySelector('input[name="provider"][value="manual"]')) {
                text('[data-summary-provider]', @json($canSubmit ? 'Pick a provider' : 'Not available'));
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
            form.querySelectorAll('[data-summary-cloud], [data-size-guide]').forEach((el) => el.hidden = !isCloud);
            text('[data-summary-provider]', isCloud ? providers[provider] : @json($allowConnect ? $manualLabel : null));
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
            const recommended = recommendations[provider]?.[region]?.[form.querySelector('input[name="sites_for"]:checked')?.value];
            fields.querySelectorAll('[data-size-option]').forEach((label) => {
                label.querySelector('[data-size-recommended]').hidden = label.dataset.sizeOption !== recommended;
            });
            if (recommended && !sizeChosenByHand) {
                fields.querySelector(`input[name="server_type"][value="${CSS.escape(recommended)}"]`).checked = true;
            }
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
            text('[data-chosen-specs]', sizeInfo ? sizeInfo.specs : 'Pick a size');
            text('[data-chosen-name]', sizeInfo ? `${sizeInfo.label} at ${providers[provider]}` : '');
            text('[data-chosen-price]', sizeInfo && sizeInfo.prices[region] !== undefined ? money(sizeInfo.prices[region]) : '—');
            form.querySelectorAll('[data-chosen-badge]').forEach((el) => el.hidden = !size || size.value !== recommended);
            const lines = sizeInfo ? sizeInfo.breakdown[region] : null;
            form.querySelectorAll('[data-line]').forEach((el) => el.textContent = lines ? money(lines[el.dataset.line]) : '—');
            text('[data-summary-per]', '/ month');
        };

        form.addEventListener('change', (event) => {
            if (event.target.dataset.name === 'server_type') sizeChosenByHand = true;
            // A new answer, or a provider with sizes of its own, asks for a fresh recommendation.
            if (['sites_for', 'provider'].includes(event.target.name)) sizeChosenByHand = false;
            sync();
        });
        sync();
    })();
</script>
