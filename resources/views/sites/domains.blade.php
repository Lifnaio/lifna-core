@php
    $bunnyService = app(\App\Services\BunnyCdnService::class);
    $lifnaHost = $site->slug . '.' . $site->siteDomain();
    $dnsTarget = $site->hasBunnyCdn() && $site->bunnyDnsTarget() ? $site->bunnyDnsTarget() : $lifnaHost;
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
    $dns = [
        'verified' => ['success', 'Connected'],
        'pending' => ['warning', 'Waiting for DNS'],
        'failed' => ['danger', 'Not pointing at Lifna'],
    ];
    $certificate = [
        'active' => 'Active',
        'pending' => 'Being issued',
        'failed' => 'Could not be issued. Check again once DNS is connected.',
    ];
    $canAdd = !$site->isFree();
    // DNS and certificates only say the address points here; whether Production answers is a separate fact.
    $production = $site->productionEnvironment;
    $deployedOnce = $production && \App\Models\Deployment::query()->where('environment_id', $production->id)->where('status', 'success')->exists();
    $reach = match (true) {
        !$production => null,
        !$deployedOnce && $production->drupal_installed_at === null => [
            'neutral',
            'Production is not live yet',
            'Domains can be connected now. Visitors see an error page until the first deployment succeeds.',
        ],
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
                <x-lifna::button icon="lucide:plus" href="#add-domain">Add domain</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if ($siteDomains->isEmpty())
        <x-lifna::empty-state :level="2" icon="lucide:link" title="No domain connected yet"
            description="The site is reachable at {{ $lifnaHost }}. Connect your own domain when you are ready to go live." />
    @endif

    @if ($reach)
        <x-lifna::alert :tone="$reach[0]" :live="false" :title="$reach[1]" class="mb-5" data-domains-reachability>{{ $reach[2] }}
            @if ($reach[0] === 'danger')
                <x-lifna::link :href="route('sites.radar', $site->slug)">Open monitoring</x-lifna::link>
            @endif
        </x-lifna::alert>
    @endif

    <x-lifna::table caption="Domains for Production" data-domain-table>
        <thead class="border-b border-line text-left text-xs text-fg-muted">
            <tr>
                <th scope="col" class="px-4 py-2.5 font-medium">Domain</th>
                <th scope="col" class="px-4 py-2.5 font-medium">DNS</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Certificate</th>
                <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @foreach ($siteDomains as $domain)
                @php
                    [$dnsTone, $dnsLabel] = $dns[$domain->domain_status] ?? ['neutral', 'Not checked yet'];
                    $certLabel = $certificate[$domain->ssl_status] ?? 'Issued once DNS is connected';
                    $menuId = 'domain-' . ($domain->id ?? 'legacy');
                @endphp
                <tr class="max-sm:relative" data-domain-row="{{ $domain->domain }}" @if ($domain->domain === $liveHost) data-default-address @endif>
                    <td data-primary class="px-4 py-3 max-sm:!pr-10">
                        <div>
                            <span class="break-all font-mono text-xs font-medium text-fg">{{ $domain->domain }}</span>
                            @if ($domain->is_primary)
                                <x-lifna::badge>Primary</x-lifna::badge>
                            @endif
                        </div>
                        @if (!$domain->is_primary && $domain->verified)
                            <span class="mt-0.5 block text-xs text-fg-muted">Redirects to the primary domain</span>
                        @endif
                        @if ($domain->check_error)
                            <span class="mt-0.5 block text-xs text-danger-fg">{{ $domain->check_error }}</span>
                        @endif
                    </td>
                    <td data-label="DNS" class="px-4 py-3">
                        <div>
                            <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$dnsTone" :label="$dnsLabel" />{{ $dnsLabel }}</span>
                            @if ($domain->last_checked_at)
                                <span class="mt-0.5 block text-xs text-fg-muted">Last checked {{ $domain->last_checked_at->diffForHumans() }}</span>
                            @endif
                        </div>
                    </td>
                    <td data-label="Certificate" class="px-4 py-3 text-fg-muted">{{ $certLabel }}</td>
                    <td data-actions class="px-4 py-3 sm:text-right">
                        <div class="flex items-center gap-1 sm:justify-end">
                            @if ($domain->domain_status !== 'verified')
                                <x-lifna::button variant="secondary" size="sm" type="button"
                                    data-submits="{{ $menuId }}-verify">{{ __('Check again') }}</x-lifna::button>
                            @endif
                            @if ($domain->id)
                                <div class="max-sm:absolute max-sm:right-2 max-sm:top-2">
                                    <x-lifna::dropdown :id="$menuId" icon="lucide:ellipsis" ariaLabel="Actions for {{ $domain->domain }}" align="right"
                                        size="sm" variant="ghost">
                                        @if ($domain->domain_status === 'verified')
                                            <x-lifna::dropdown-item icon="lucide:refresh-cw"
                                                data-submits="{{ $menuId }}-verify">{{ __('Check again') }}</x-lifna::dropdown-item>
                                        @endif
                                        @if ($domain->verified && !$domain->is_primary)
                                            <x-lifna::dropdown-item icon="lucide:star"
                                                data-submits="{{ $menuId }}-primary">{{ __('Make primary') }}</x-lifna::dropdown-item>
                                        @endif
                                        <x-lifna::dropdown-item icon="lucide:external-link" :href="'https://' . $domain->domain" target="_blank"
                                            rel="noopener">Visit</x-lifna::dropdown-item>
                                        <x-lifna::dropdown-separator />
                                        <x-lifna::dropdown-item icon="lucide:trash-2"
                                            onclick="openConfirmModal('{{ $menuId }}-remove')">Remove…</x-lifna::dropdown-item>
                                    </x-lifna::dropdown>
                                </div>
                            @endif
                        </div>
                        @if ($domain->id)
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
                            <form id="{{ $menuId }}-verify" method="POST" action="{{ route('sites.domain.verify', $site->slug) }}" hidden>@csrf</form>
                        @endif
                    </td>
                </tr>
            @endforeach
            <tr data-lifna-address @if ($lifnaHost === $liveHost) data-default-address @endif>
                <td data-primary class="px-4 py-3">
                    <span class="break-all font-mono text-xs text-fg-muted">{{ $lifnaHost }}</span>
                    <span class="mt-0.5 block text-xs text-fg-muted">Lifna address, always available</span>
                </td>
                <td data-label="DNS" class="px-4 py-3"><span class="flex items-center gap-1.5"><x-lifna::status-dot tone="success"
                            label="Connected" />Connected</span></td>
                <td data-label="Certificate" class="px-4 py-3 text-fg-muted">Active</td>
                <td data-actions class="px-4 py-3 sm:text-right">
                    <x-lifna::link :href="'https://' . $lifnaHost" :external="true" :subtle="true" class="text-sm">Visit</x-lifna::link>
                </td>
            </tr>
        </tbody>
    </x-lifna::table>

    @if ($waiting->isNotEmpty())
        <x-lifna::alert tone="warning" :live="false" class="mt-5" data-dns-waiting :title="$waiting->count() === 1
            ? $waiting->first()->domain . ' is not pointing at Lifna yet'
            : $waiting->count() . ' domains are not pointing at Lifna yet'">
            Add {{ $waiting->count() === 1 ? 'this record' : 'these records' }} at your DNS provider, then choose Check again. For a root domain such as
            example.com, use an ALIAS or ANAME record, or CNAME flattening, in place of CNAME.
            <div class="mt-3">
                @php $dnsRecords = $waiting->map(fn($waitingDomain) => $waitingDomain->domain . '   CNAME   ' . $dnsTarget)->implode("\n"); @endphp
                <x-lifna::code-block language="dns">{{ $dnsRecords }}</x-lifna::code-block>
            </div>
        </x-lifna::alert>
    @endif

    <section id="add-domain" aria-labelledby="add-domain-h" class="mt-8 scroll-mt-6">
        <h2 id="add-domain-h" class="mb-3 text-sm font-semibold text-fg">Add a domain</h2>
        <div class="rounded-card border border-line bg-surface p-4">
            @if (!$canAdd)
                <p class="text-fg-muted">Activate Live before adding production domains. <x-lifna::link :href="route('sites.settings', $site->slug) . '#plan'">See plans</x-lifna::link></p>
            @else
                <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                    @csrf
                    <div class="min-w-0 flex-1">
                        <x-lifna::label for="new-domain">Domain</x-lifna::label>
                        <x-lifna::input id="new-domain" name="custom_domain" placeholder="www.example.com" required autocomplete="off" spellcheck="false"
                            :error="$errors->get('custom_domain')" />
                    </div>
                    <x-lifna::button type="submit" icon="lucide:plus">Add domain</x-lifna::button>
                </form>
                <p class="mt-3 text-xs text-fg-muted">
                    Then point it at Lifna with a record at your DNS provider. For a subdomain, create a CNAME to
                    <code class="font-mono text-fg">{{ $dnsTarget }}</code>. For a root domain, use ALIAS, ANAME, or CNAME flattening to the same address.
                </p>
            @endif
        </div>
    </section>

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
                <x-lifna::alert tone="warning" :live="false" class="mt-4">{{ $site->bunny_last_error }}</x-lifna::alert>
            @endif
        @elseif ($bunnyService->configured())
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="flex items-center gap-1.5 text-fg"><x-lifna::status-dot tone="neutral" label="Off" />Off</p>
                <form method="POST" action="{{ route('sites.cdn.enable', $site->slug) }}">
                    @csrf
                    <x-lifna::button variant="secondary" icon="lucide:cloud" type="submit">Turn on the CDN</x-lifna::button>
                </form>
            </div>
            <p class="mt-3 text-xs text-fg-muted">Once it is on, point your domains at the CDN address shown here instead of the Lifna address.</p>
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
            });
        </script>
    @endonce
</x-app-layout>
