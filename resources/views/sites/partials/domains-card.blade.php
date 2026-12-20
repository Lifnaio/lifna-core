@php
    $customDomainTarget = $site->hasBunnyCdn() && $site->bunnyDnsTarget() ? $site->bunnyDnsTarget() : $site->slug . '.' . $site->siteDomain();
    $siteDomains = $site->domains;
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
    $domainsNeedingDns = $siteDomains->filter(fn($domain) => $domain->domain_status !== 'verified');
    $domainsNeedingDnsLabel = $domainsNeedingDns->count() === 1 ? '1 domain needs DNS' : $domainsNeedingDns->count() . ' domains need DNS';
@endphp
<x-card id="domains" class="scroll-mt-6" title="Domains" subtitle="Production hostnames, DNS verification, and the default public URL.">
    @if ($domainsNeedingDns->isNotEmpty())
        <x-slot:actions>
            <x-badge tone="warning">{{ $domainsNeedingDnsLabel }}</x-badge>
        </x-slot:actions>
    @elseif ($siteDomains->isNotEmpty())
        <x-slot:actions>
            <x-badge tone="success" icon="lucide:check">All verified</x-badge>
        </x-slot:actions>
    @endif
    <div class="space-y-4">
        @if ($site->isFree())
            <div class="rounded-xl border border-warning-line bg-warning-soft px-4 py-3 text-sm text-warning-fg">
                Activate Live before adding production domains.
            </div>
        @else
            @if ($siteDomains->isNotEmpty())
                <div class="overflow-hidden rounded-xl border border-line">
                    <div class="divide-y divide-line">
                        @foreach ($siteDomains as $domain)
                            @php
                                $dnsTone =
                                    ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$domain->domain_status] ??
                                    'neutral';
                                $sslTone =
                                    ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$domain->ssl_status] ??
                                    'neutral';
                            @endphp
                            <div class="bg-surface p-4" data-domain-row="{{ $domain->domain }}">
                                <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                    <div class="min-w-0 space-y-2">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <code class="max-w-full truncate rounded bg-subtle px-2 py-1 text-xs text-fg-muted">{{ $domain->domain }}</code>
                                            @if ($domain->is_primary)
                                                <x-badge tone="info">Default</x-badge>
                                            @endif
                                            <x-badge :tone="$dnsTone">DNS {{ ucfirst($domain->domain_status) }}</x-badge>
                                            <x-badge :tone="$sslTone">SSL {{ ucfirst($domain->ssl_status) }}</x-badge>
                                        </div>
                                        @if ($domain->check_error)
                                            <p class="text-xs text-danger-fg">{{ $domain->check_error }}</p>
                                        @endif
                                        @if ($domain->last_checked_at)
                                            <p class="text-xs text-fg-subtle">Last checked {{ $domain->last_checked_at->diffForHumans() }}</p>
                                        @endif
                                    </div>

                                    <div class="flex shrink-0 flex-wrap gap-2">
                                        @if ($domain->id)
                                            <form method="POST" action="{{ route('sites.domains.verify', [$site->slug, $domain->id]) }}">
                                                @csrf
                                                <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                            </form>
                                            @if ($domain->verified && !$domain->is_primary)
                                                <form method="POST" action="{{ route('sites.domains.primary', [$site->slug, $domain->id]) }}">
                                                    @csrf
                                                    <x-button variant="secondary" size="sm" icon="lucide:star">Set default</x-button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('sites.domains.remove', [$site->slug, $domain->id]) }}"
                                                onsubmit="return confirm('Remove this domain?')">
                                                @csrf
                                                @method('DELETE')
                                                <x-button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('sites.domain.verify', $site->slug) }}">
                                                @csrf
                                                <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            <details class="group rounded-xl border border-line bg-subtle text-sm text-fg-muted" @if ($domainsNeedingDns->isNotEmpty() || $siteDomains->isEmpty()) open @endif>
                <summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-3">
                    <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-subtle transition-transform group-open:rotate-90"></iconify-icon>
                    <span class="font-semibold text-fg">Point your DNS here</span>
                    @if ($siteDomains->isNotEmpty() && $domainsNeedingDns->isEmpty())
                        <span class="text-xs text-fg-muted">All domains already point to Lifna.</span>
                    @endif
                </summary>
                <div class="grid gap-4 border-t border-line p-4 lg:grid-cols-[minmax(0,1fr),minmax(280px,0.9fr)] lg:items-start">
                    <p class="text-xs leading-5 text-fg-muted">
                        Add this record at your DNS provider. For a subdomain, create a CNAME. For a root domain, use ALIAS, ANAME, or CNAME
                        flattening.
                    </p>
                    <div class="overflow-hidden rounded-xl border border-line bg-surface">
                        <div class="grid grid-cols-[88px,minmax(0,1fr)] border-b border-line text-xs">
                            <span class="bg-subtle px-3 py-2 font-semibold text-fg-muted">Host</span>
                            @if ($domainsNeedingDns->isNotEmpty())
                                <code class="break-all px-3 py-2 font-mono text-fg">{{ $domainsNeedingDns->pluck('domain')->implode(', ') }}</code>
                            @elseif ($siteDomains->isNotEmpty())
                                <code class="break-all px-3 py-2 font-mono text-fg">{{ $siteDomains->pluck('domain')->implode(', ') }}</code>
                            @else
                                <span class="px-3 py-2 text-fg-muted">The domain you add below</span>
                            @endif
                        </div>
                        <div class="grid grid-cols-[88px,minmax(0,1fr)] border-b border-line text-xs">
                            <span class="bg-subtle px-3 py-2 font-semibold text-fg-muted">Type</span>
                            <code class="px-3 py-2 font-mono text-fg">CNAME</code>
                        </div>
                        <div class="grid grid-cols-[88px,minmax(0,1fr)] text-xs">
                            <span class="bg-subtle px-3 py-2 font-semibold text-fg-muted">Value</span>
                            <code class="break-all px-3 py-2 font-mono text-fg">{{ $customDomainTarget }}</code>
                        </div>
                    </div>
                </div>
            </details>

            <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="grid gap-3 sm:grid-cols-[minmax(0,1fr),auto]">
                @csrf
                <label class="block">
                    <span class="sr-only">Domain</span>
                    <input type="text" name="custom_domain" placeholder="Add a domain, e.g. www.example.com" required
                        class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                </label>
                <x-button variant="primary" size="sm" icon="lucide:plus">Add domain</x-button>
            </form>
        @endif
    </div>
</x-card>
