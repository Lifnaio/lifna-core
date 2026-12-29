@php
    $bunnyService = app(\App\Services\BunnyCdnService::class);
    $lifnaHost = $site->slug . '.' . $site->siteDomain();
    $verifier = app(\App\Services\DomainVerifier::class);
    // On a Pod there is no address to give out until the CDN is there, so ask for that before showing any record.
    $needsAddress = $site->needsCdnForDomains() && $bunnyService->configured();
    $liveHost = parse_url($site->main_url, PHP_URL_HOST);
    $siteDomains = $site->domains->sortByDesc('is_primary')->values();
    if ($siteDomains->isEmpty() && $site->custom_domain) {
        $siteDomains = collect([
            (object) [
                'id' => null,
                'domain' => $site->custom_domain,
                'is_primary' => true,
                'verified' => $site->custom_domain_verified,
                'domain_status' => $site->domain_status,
                'ssl_status' => $site->ssl_status,
                'check_error' => $site->domain_check_error,
                'last_checked_at' => $site->domain_last_checked_at,
            ],
        ]);
    }
    $waiting = $siteDomains->filter(fn($domain) => $domain->domain_status !== 'verified')->values();
    $lastChecked = $waiting->pluck('last_checked_at')->filter()->max();
    $records = $needsAddress
        ? collect()
        : $waiting->map(
            fn($domain) => ['domain' => $domain->domain, 'found' => $domain->check_error] +
                $verifier->dnsRecord($domain->domain, $verifier->expectedSiteTarget($site)),
        );
    $rootRecord = $records->firstWhere('root', true);
    $statusOf = fn($domain): array => match (true) {
        $domain->domain_status !== 'verified' => ['warning', 'Waiting for DNS', null],
        $domain->ssl_status === 'active' => ['success', 'Connected', 'HTTPS certificate active'],
        $domain->ssl_status === 'failed' => [
            'danger',
            'Certificate failed',
            'DNS is connected, but the HTTPS certificate could not be issued. Choose Check again to retry.',
        ],
        default => ['running', 'Issuing the certificate', 'DNS is connected. HTTPS usually follows within a few minutes.'],
    };
    $canAdd = !$site->isFree();
    // DNS and certificates only say the address points here; whether Production answers is a separate fact.
    $production = $site->productionEnvironment;
    $deployedOnce = $production && \App\Models\Deployment::query()->where('environment_id', $production->id)->where('status', 'success')->exists();
    $notLive = $production && !$deployedOnce && $production->drupal_installed_at === null;
    $reach = match (true) {
        !$production => null,
        $notLive => ['neutral', 'Production is not live yet', 'You can connect domains now. Visitors see an error page until the first deployment succeeds.'],
        $production->last_health_check_at === null => [
            'neutral',
            'Production has not been checked yet',
            'Lifna shows whether the site answers once the first health check runs.',
        ],
        !$production->health_ok => [
            'danger',
            'Production is not responding',
            ($production->health_message ?: 'The site did not answer its last health check.') . ' DNS can still show as connected.',
        ],
        default => null,
    };
@endphp
<x-app-layout :title="$site->name . ' domains'" :currentSite="$site">
    <x-page-header title="Domains" subtitle="The addresses people use to reach Production, and whether each one is working." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Domains'],
    ]">
        @if ($canAdd)
            <x-slot:actions>
                <x-lifna::button icon="lucide:plus" type="button" data-lifna-open="add-domain">Add domain</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if ($reach)
        <x-lifna::alert :tone="$reach[0]" :live="false" :title="$reach[1]" class="mb-5" data-domains-reachability>{{ $reach[2] }}
            @if ($reach[0] === 'danger')
                <x-lifna::link :href="route('sites.radar', array_filter([$site->slug, 'env' => $site->productionEnvironment?->slug]))">Open monitoring</x-lifna::link>
            @endif
        </x-lifna::alert>
    @endif

    @if ($waiting->isNotEmpty())
        <x-lifna::card :level="2" class="mb-5" data-dns-waiting :title="$waiting->count() === 1 ? 'Connect ' . $waiting->first()->domain : 'Connect ' . $waiting->count() . ' domains'" :subtitle="$needsAddress
            ? 'Lifna first needs to set up the address your domains point at. It takes a few seconds.'
            : ($waiting->count() === 1 ? 'Add this record' : 'Add these records') .
                ' wherever you manage DNS for the domain. HTTPS is set up for you afterwards.'">
            @if ($needsAddress)
                <form method="POST" action="{{ route('sites.cdn.enable', $site->slug) }}">
                    @csrf
                    <x-lifna::button type="submit">Set up the address</x-lifna::button>
                </form>
            @else
                <x-lifna::table caption="DNS records to add" class="!shadow-none" data-dns-records>
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            @foreach (['Type', 'Name', 'Value', 'Found now'] as $column)
                                <th scope="col" class="px-4 py-2.5 font-medium">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($records as $record)
                            <tr class="align-top" data-dns-record="{{ $record['domain'] }}">
                                <td data-primary class="px-4 py-3 font-mono text-xs leading-6 text-fg">{{ $record['type'] }}</td>
                                @foreach (['Name' => $record['name'], 'Value' => $record['value']] as $label => $value)
                                    <td data-label="{{ $label }}" class="px-4 py-3">
                                        <div>
                                            <span class="flex items-start gap-1">
                                                <code class="min-w-0 font-mono text-xs leading-6 text-fg"><x-host-name :host="$value" /></code>
                                                <button type="button" data-copy-value="{{ $value }}"
                                                    class="inline-flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent"
                                                    aria-label="Copy the {{ strtolower($label) }} for {{ $record['domain'] }}">
                                                    <iconify-icon icon="lucide:copy" aria-hidden="true"></iconify-icon>
                                                </button>
                                            </span>
                                            @if ($label === 'Name')
                                                <span class="block text-xs text-fg-muted">for <x-host-name :host="$record['domain']" /></span>
                                            @endif
                                        </div>
                                    </td>
                                @endforeach
                                <td data-label="Found now" class="px-4 py-3 text-xs leading-6 text-fg-muted">{{ $record['found'] ?: 'Not checked yet' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>

                @if ($rootRecord)
                    <p class="mt-3 text-sm text-fg-muted" data-root-domain-help>
                        <span class="font-medium text-fg">{{ $rootRecord['domain'] }} is a root domain, so it needs an ALIAS record.</span>
                        Some providers call it ANAME. On Cloudflare, add a CNAME and set it to DNS only.
                    </p>
                @endif

                <div class="mt-4 flex flex-wrap items-center gap-x-3 gap-y-2">
                    <form method="POST" action="{{ route('sites.domains.verify-waiting', $site->slug) }}">
                        @csrf
                        <x-lifna::button variant="secondary" icon="lucide:refresh-cw" type="submit">Check now</x-lifna::button>
                    </form>
                    <p class="text-xs text-fg-muted">
                        @if ($lastChecked)
                            Last checked {{ $lastChecked->diffForHumans() }}.
                        @endif
                        Lifna also checks every 30 minutes, so you can leave this page.
                    </p>
                </div>
            @endif
        </x-lifna::card>
    @endif

    <x-lifna::table caption="Domains for Production" data-domain-table>
        <thead class="border-b border-line text-left text-xs text-fg-muted">
            <tr>
                <th scope="col" class="px-4 py-2.5 font-medium">Domain</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @foreach ($siteDomains as $domain)
                @php
                    [$tone, $label, $detail] = $statusOf($domain);
                    $menuId = 'domain-' . ($domain->id ?? 'legacy');
                @endphp
                <tr class="max-sm:relative" data-domain-row="{{ $domain->domain }}" @if ($domain->domain === $liveHost) data-default-address @endif>
                    <td data-primary class="px-4 py-3 max-sm:!pr-10">
                        <div>
                            <x-host-name :host="$domain->domain" class="font-mono text-xs font-medium text-fg" />
                            @if ($domain->is_primary)
                                <x-lifna::badge>Primary</x-lifna::badge>
                            @endif
                        </div>
                        @if (!$domain->is_primary && $domain->verified)
                            <span class="mt-0.5 block text-xs text-fg-muted">Redirects to the primary domain</span>
                        @endif
                    </td>
                    <td data-label="Status" class="px-4 py-3">
                        <div>
                            <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$tone" :label="$label" />{{ $label }}</span>
                            @if ($detail)
                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $detail }}</span>
                            @endif
                        </div>
                    </td>
                    <td data-actions class="px-4 py-3 sm:text-right">
                        @if ($domain->id)
                            <div class="flex items-center gap-1 max-sm:absolute max-sm:right-2 max-sm:top-2 sm:justify-end">
                                <x-lifna::dropdown :id="$menuId" icon="lucide:ellipsis" ariaLabel="Actions for {{ $domain->domain }}" align="right"
                                    size="sm" variant="ghost">
                                    <x-lifna::dropdown-item icon="lucide:refresh-cw"
                                        data-submits="{{ $menuId }}-verify">{{ __('Check again') }}</x-lifna::dropdown-item>
                                    @if ($domain->verified && !$domain->is_primary)
                                        <x-lifna::dropdown-item icon="lucide:star"
                                            data-submits="{{ $menuId }}-primary">{{ __('Make primary') }}</x-lifna::dropdown-item>
                                    @endif
                                    @if ($domain->verified)
                                        <x-lifna::dropdown-item icon="lucide:external-link" :href="'https://' . $domain->domain" target="_blank"
                                            rel="noopener">Visit</x-lifna::dropdown-item>
                                    @endif
                                    <x-lifna::dropdown-separator />
                                    <x-lifna::dropdown-item icon="lucide:trash-2"
                                        onclick="openConfirmModal('{{ $menuId }}-remove')">Remove…</x-lifna::dropdown-item>
                                </x-lifna::dropdown>
                            </div>
                            <form id="{{ $menuId }}-verify" method="POST" action="{{ route('sites.domains.verify', [$site->slug, $domain->id]) }}"
                                hidden>@csrf</form>
                            @if ($domain->verified && !$domain->is_primary)
                                <form id="{{ $menuId }}-primary" method="POST"
                                    action="{{ route('sites.domains.primary', [$site->slug, $domain->id]) }}" hidden>@csrf</form>
                            @endif
                            <x-confirm-modal :id="$menuId . '-remove'" :title="'Remove ' . $domain->domain . '?'"
                                message="Visitors using this address will no longer reach the site. You can add it again later." confirmLabel="Remove"
                                :action="route('sites.domains.remove', [$site->slug, $domain->id])" method="DELETE" />
                        @else
                            <form method="POST" action="{{ route('sites.domain.verify', $site->slug) }}">
                                @csrf
                                <x-lifna::button variant="secondary" size="sm" type="submit">{{ __('Check again') }}</x-lifna::button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            <tr data-lifna-address @if ($lifnaHost === $liveHost) data-default-address @endif>
                <td data-primary class="px-4 py-3">
                    <x-host-name :host="$lifnaHost" class="font-mono text-xs text-fg-muted" />
                    <span class="mt-0.5 block text-xs text-fg-muted">Lifna address, included with the site</span>
                </td>
                <td data-label="Status" class="px-4 py-3">
                    @php [$tone, $label] = $notLive ? ['pending', 'Ready for the first deployment'] : ['success', 'Connected']; @endphp
                    <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$tone" :label="$label" />{{ $label }}</span>
                </td>
                <td data-actions class="px-4 py-3 sm:text-right">
                    @if (!$notLive)
                        <x-lifna::link :href="'https://' . $lifnaHost" :external="true" :subtle="true" class="text-sm">Visit</x-lifna::link>
                    @endif
                </td>
            </tr>
        </tbody>
    </x-lifna::table>

    @if (!$canAdd)
        <p class="mt-3 text-sm text-fg-muted">Activate Live before adding production domains. <x-lifna::link :href="route('sites.settings', $site->slug) . '#plan'">See plans</x-lifna::link></p>
    @elseif ($siteDomains->isEmpty())
        <p class="mt-3 text-sm text-fg-muted">No domain of your own yet. Add one when you are ready to go live.</p>
    @endif

    @if ($canAdd)
        <x-lifna::dialog id="add-domain" title="Add a domain" description="Lifna shows you the DNS record to add next.">
            <form id="add-domain-form" method="POST" action="{{ route('sites.domain', $site->slug) }}">
                @csrf
                <x-lifna::label for="new-domain">Domain</x-lifna::label>
                <x-lifna::input id="new-domain" name="custom_domain" :value="old('custom_domain')" placeholder="www.example.com" required autocomplete="off"
                    autocapitalize="none" spellcheck="false" inputmode="url" :error="$errors->get('custom_domain')" />
                <p class="mt-2 text-xs text-fg-muted">To use both example.com and www.example.com, add each one. The first you add is the primary, and the
                    others
                    redirect to it.</p>
            </form>
            <x-slot:footer>
                <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                <x-lifna::button type="submit" form="add-domain-form">Add domain</x-lifna::button>
            </x-slot:footer>
        </x-lifna::dialog>
    @endif

    <x-lifna::card id="cdn" title="CDN" subtitle="Pages and files are cached close to your visitors." :level="2" class="mt-8 scroll-mt-6"
        data-cdn-card>
        @if ($site->hasBunnyCdn())
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="flex items-center gap-1.5 text-fg">
                    <x-lifna::status-dot tone="success" label="On" />On
                    <span class="flex items-center gap-1.5 text-fg-muted" data-cdn-provider="bunny">· <x-lifna::brand-logo brand="bunny"
                            size="sm" />Bunny CDN</span>
                    @if ($site->bunny_last_synced_at)
                        <span class="text-fg-muted">· settings synced {{ $site->bunny_last_synced_at->diffForHumans() }}</span>
                    @endif
                </p>
                <form method="POST" action="{{ route('sites.cdn.purge', $site->slug) }}">
                    @csrf
                    <x-lifna::button variant="secondary" icon="lucide:eraser" type="submit">Clear the cache</x-lifna::button>
                </form>
            </div>
            <dl class="mt-4 grid gap-3 text-xs sm:grid-cols-2">
                <div>
                    <dt class="text-fg-muted">CDN address</dt>
                    <dd class="mt-0.5 break-all font-mono text-fg">{{ $site->bunny_cdn_hostname }}</dd>
                </div>
                <div>
                    <dt class="text-fg-muted">Fetches pages from</dt>
                    <dd class="mt-0.5 break-all font-mono text-fg">{{ $bunnyService->originUrl($site) }}</dd>
                </div>
            </dl>
            @if ($site->bunny_last_error)
                <x-lifna::alert tone="warning" :live="false" class="mt-4" title="The last CDN change did not finish" data-cdn-error>
                    The DNS records for your domains have not changed. Bunny CDN answered: {{ $site->bunny_last_error }}
                    <x-slot:actions>
                        <form method="POST" action="{{ route('sites.cdn.enable', $site->slug) }}">
                            @csrf
                            <x-lifna::button variant="secondary" size="sm" type="submit">Try again</x-lifna::button>
                        </form>
                    </x-slot:actions>
                </x-lifna::alert>
            @endif
        @elseif ($bunnyService->configured())
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="flex items-center gap-1.5 text-fg"><x-lifna::status-dot tone="neutral" label="Off" />Off</p>
                <form method="POST" action="{{ route('sites.cdn.enable', $site->slug) }}">
                    @csrf
                    <x-lifna::button variant="secondary" icon="lucide:cloud" type="submit">Turn on the CDN</x-lifna::button>
                </form>
            </div>
            <p class="mt-3 text-xs text-fg-muted">Turning it on changes the address your domains point at. A connected domain keeps working, and uses the CDN
                once
                you update its DNS record.</p>
        @else
            <p class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot tone="neutral" label="Off" />The CDN is not available on this Lifna
                install.</p>
        @endif
    </x-lifna::card>

    @once
        <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
            // A menu item cannot be a submit button, so it submits the hidden form it names.
            document.addEventListener('click', event => {
                const item = event.target.closest('[data-submits]');
                if (item) document.getElementById(item.dataset.submits)?.requestSubmit();

                const copy = event.target.closest('[data-copy-value]');
                if (copy) {
                    navigator.clipboard?.writeText(copy.dataset.copyValue).then(() => {
                        const icon = copy.querySelector('iconify-icon');
                        icon?.setAttribute('icon', 'lucide:check');
                        setTimeout(() => icon?.setAttribute('icon', 'lucide:copy'), 1500);
                    });
                }
            });
            @if ($errors->has('custom_domain') && $canAdd)
                document.addEventListener('DOMContentLoaded', () => document.getElementById('add-domain')?.showModal());
            @endif
        </script>
    @endonce
</x-app-layout>
