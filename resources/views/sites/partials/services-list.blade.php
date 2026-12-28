@php
    $mariadbTag = str((string) config('lifna.mariadb.image'))->afterLast(':')->value();
    $mariadbName = is_numeric($mariadbTag) ? 'MariaDB ' . $mariadbTag : 'MariaDB';
    $addonState = [
        'redis_enabled' => (bool) $site->redis_enabled,
        'meilisearch_enabled' => (bool) $site->meilisearch_enabled,
        'rabbitmq_enabled' => (bool) $site->rabbitmq_enabled,
    ];
    $priced = $site->usesPerSitePlan();
    $meilisearchPrice = !$priced ? 'uses your server’s memory' : '£' . number_format(config('lifna.meilisearch.price_pence') / 100, 2) . '/mo';
    $rabbitmqPrice = !$priced ? 'uses your server’s memory' : '£' . number_format(config('lifna.rabbitmq.price_pence') / 100, 2) . '/mo';
    $services = [
        [
            'key' => 'redis_enabled',
            'icon' => 'lucide:zap',
            'name' => 'Valkey cache',
            'price' => 'free',
            'description' => 'Page and entity cache for faster Drupal responses, most noticeable for logged-in visitors. Drupal’s Redis module works with it.',
            'docs' => null,
            'vars' => null,
            'loses' => 'Turning it off empties the cache.',
            'locked' => false,
        ],
        [
            'key' => 'meilisearch_enabled',
            'icon' => 'lucide:search',
            'name' => 'Meilisearch',
            'price' => $meilisearchPrice,
            'description' =>
                'Fast, typo-tolerant site search. Each environment gets its own private search engine (' .
                \Illuminate\Support\Number::fileSize(\App\Services\RealSiteProvisioningService::memoryBytes(config('lifna.meilisearch.memory'))) .
                ' of memory at most).',
            'docs' => [route('docs.setting-up-a-site') . '#use-meilisearch', 'Meilisearch Drupal module'],
            'vars' => ['MEILISEARCH_URL', 'MEILISEARCH_API_KEY'],
            'loses' => 'Turning it off deletes the search indexes.',
            'locked' => $site->isFree() && !$site->meilisearch_enabled,
        ],
        [
            'key' => 'rabbitmq_enabled',
            'icon' => 'lucide:list-ordered',
            'name' => 'RabbitMQ',
            'price' => $rabbitmqPrice,
            'description' =>
                'A message broker for Drupal queues and background jobs. Each environment gets its own private broker (' .
                config('lifna.rabbitmq.memory') .
                ' memory).',
            'docs' => [route('docs.setting-up-a-site') . '#use-rabbitmq', 'Bunny Drupal module'],
            'vars' => ['RABBITMQ_URL', 'RABBITMQ_*'],
            'loses' => 'Turning it off deletes any queued messages.',
            'locked' => $site->isFree() && !$site->rabbitmq_enabled,
        ],
    ];
    $legacyPhp = in_array($site->php_version, config('lifna.legacy_php_versions', []), true);
    $differentPhp = $site->environments->filter(fn($environment) => $environment->phpVersion() !== $site->php_version);
    $differentPhpText = $differentPhp->map(fn($environment) => $environment->label() . ' runs PHP ' . $environment->phpVersion())->join(', ', ' and ');
    $legacyInUse = $site->environments
        ->toBase()
        ->map(fn($environment) => $environment->phpVersion())
        ->push((string) $site->php_version)
        ->intersect(config('lifna.legacy_php_versions', []))
        ->unique();
    $phpWarnings = collect($phpVersions)->mapWithKeys(function ($version) use ($legacyInUse) {
        $lost = $legacyInUse->reject(fn($legacy) => $legacy === $version)->join(', ', ' or ');

        return [
            $version =>
                "Every environment on this site restarts on PHP {$version}. Check your modules support it first." .
                ($lost !== '' ? " You can't switch back to PHP {$lost} afterwards." : ''),
        ];
    });
@endphp

<section id="add-ons" class="scroll-mt-6" aria-labelledby="services-heading" data-services-list>
    <div class="mb-3">
        <h2 id="services-heading" class="text-base font-semibold text-fg">Services</h2>
        <p class="text-sm text-fg-muted">Site-wide, shared by every environment. Changes restart provisioned environments to apply.</p>
    </div>
    <div class="divide-y divide-line rounded-card border border-line bg-surface text-sm">
        <div id="runtime" class="flex scroll-mt-6 flex-wrap items-center justify-between gap-3 p-4" data-service="php">
            <div class="flex min-w-0 items-start gap-3">
                <iconify-icon icon="lucide:code" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                <div class="min-w-0">
                    <p class="font-medium text-fg">PHP {{ $site->php_version }}</p>
                    <p class="text-fg-muted">Runs your Drupal code.</p>
                    @if ($legacyPhp)
                        <p class="mt-1 text-xs text-warning-fg">
                            {{ 'PHP ' . $site->php_version . " keeps working on this site. Once you switch to a newer version you can't switch back." }}</p>
                    @endif
                    @if ($differentPhp->isNotEmpty())
                        <p class="mt-1 text-xs text-fg-muted">{{ $differentPhpText }}. Picking a version here moves every environment to it.</p>
                    @endif
                    @error('php_version')
                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                    @enderror
                    @error('confirm_runtime_change')
                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>
            </div>
            <div class="flex shrink-0 flex-wrap gap-2" role="group" aria-label="PHP version">
                @foreach ($phpVersions as $version)
                    @php
                        $isSitePhp = $version === $site->php_version;
                        $alreadyEverywhere = $isSitePhp && $differentPhp->isEmpty();
                    @endphp
                    <x-lifna::button size="sm" :variant="$isSitePhp ? 'primary' : 'secondary'" type="button" aria-pressed="{{ $isSitePhp ? 'true' : 'false' }}" :disabled="$alreadyEverywhere"
                        :onclick="$alreadyEverywhere ? null : 'openConfirmModal(\'confirm-site-php-' . str_replace('.', '-', $version) . '\')'">PHP {{ $version }}</x-lifna::button>
                @endforeach
            </div>
        </div>
        <div id="database" class="flex scroll-mt-6 flex-wrap items-center justify-between gap-3 p-4" data-service="database">
            <div class="flex min-w-0 items-start gap-3">
                <iconify-icon icon="lucide:database" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                <div class="min-w-0">
                    <p class="font-medium text-fg">{{ $mariadbName }}</p>
                    <p class="text-fg-muted">Database for every environment. Always on. Managed by Lifna, with isolated credentials per environment.</p>
                </div>
            </div>
            <span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot tone="success" label="On" />On</span>
        </div>
        @foreach ($services as $service)
            @php
                $on = $addonState[$service['key']];
                $dialogId = 'service-' . str($service['key'])->before('_enabled');
                $target = array_merge($addonState, [$service['key'] => !$on]);
                $action = ($on ? 'Turn off ' : 'Turn on ') . $service['name'];
            @endphp
            <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-addon="{{ str($service['key'])->before('_enabled') }}">
                <div class="flex min-w-0 items-start gap-3">
                    <iconify-icon icon="{{ $service['icon'] }}" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    <div class="min-w-0">
                        <p class="font-medium text-fg">{{ $service['name'] }} <span
                                class="ml-1 text-xs font-normal {{ $service['price'] === 'free' ? 'text-success-fg' : 'text-fg-muted' }}">{{ $service['price'] }}</span>
                        </p>
                        <p class="text-fg-muted">{{ $service['description'] }}</p>
                        @if ($service['vars'])
                            <p class="mt-1 text-xs text-fg-muted">Sets
                                @foreach ($service['vars'] as $var)
                                    <code>{{ $var }}</code>{{ $loop->last ? '.' : ' and' }}
                                @endforeach
                                @if ($service['docs'])
                                    <x-lifna::link :href="$service['docs'][0]">{{ 'Use it with the ' . $service['docs'][1] }}</x-lifna::link>
                                @endif
                            </p>
                        @endif
                        @if ($service['locked'])
                            <p class="mt-1 text-xs text-warning-fg">Available on paid plans. Activate a plan to turn it on.</p>
                        @endif
                        @error($service['key'])
                            <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
                <span class="flex items-center gap-3 text-fg-muted">
                    <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$on ? 'success' : 'neutral'" :label="$on ? 'On' : 'Off'" />{{ $on ? 'On' : 'Off' }}</span>
                    @if ($service['locked'])
                        <x-lifna::button variant="secondary" size="sm" :href="route('sites.settings', [$site->slug, 'tab' => 'plan'])">Activate a plan</x-lifna::button>
                    @else
                        <x-lifna::button variant="secondary" size="sm" type="button" data-lifna-open="{{ $dialogId }}"
                            aria-label="{{ $action }}">{{ $on ? 'Turn off' : 'Turn on' }}</x-lifna::button>
                    @endif
                </span>
            </div>
            @unless ($service['locked'])
                <x-lifna::dialog :id="$dialogId" :title="$action . '?'" :description="'Every provisioned environment restarts to apply it.'">
                    <form method="POST" action="{{ route('sites.addons', $site->slug) }}" class="space-y-4">
                        @csrf
                        @foreach ($target as $field => $value)
                            <input type="hidden" name="{{ $field }}" value="{{ $value ? '1' : '0' }}">
                        @endforeach
                        <p class="text-sm text-fg-muted">
                            {{ $on ? $service['loses'] : ($service['price'] === 'free' ? 'It is included in every plan.' : $service['price'] . ' is added to this site\'s bill.') }}
                        </p>
                        <div class="flex justify-end gap-2">
                            <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                            <x-lifna::button type="submit" :variant="$on ? 'danger' : 'primary'">{{ $on ? 'Turn off' : 'Turn on' }}</x-lifna::button>
                        </div>
                    </form>
                </x-lifna::dialog>
            @endunless
        @endforeach
    </div>
    <p class="mt-3 text-xs text-fg-muted">What the site uses over time is on its
        <x-lifna::link :href="route('sites.usage', $site->slug)">Usage page</x-lifna::link>.
    </p>

    @foreach ($phpVersions as $version)
        @continue($version === $site->php_version && $differentPhp->isEmpty())
        <x-lifna::confirm-modal :id="'confirm-site-php-' . str_replace('.', '-', $version)" :title="'Switch every environment to PHP ' . $version . '?'" :message="$phpWarnings[$version]" :confirmLabel="'Switch to PHP ' . $version" confirmTone="warning" :action="route('sites.runtime', $site->slug)">
            <x-slot:form>
                <input type="hidden" name="php_version" value="{{ $version }}">
                <input type="hidden" name="confirm_runtime_change" value="1">
            </x-slot:form>
        </x-lifna::confirm-modal>
    @endforeach
</section>
