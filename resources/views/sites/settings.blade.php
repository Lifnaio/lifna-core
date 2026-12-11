@php
    $accessAllowedIpsText = old('access_allowed_ips', implode("\n", $site->accessAllowedIps()));
    $bunnyService = app(\App\Services\BunnyCdnService::class);
    $bunnyConfigured = $bunnyService->configured();
    $bunnyOrigin = $bunnyService->originUrl($site);
    $buildCommands = $site->buildCommands()->get();
    $customDomainTarget = $site->hasBunnyCdn() && $site->bunnyDnsTarget() ? $site->bunnyDnsTarget() : $site->slug . '.' . config('lifna.domain');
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
    $environmentTypeOptions = [
        'production' => 'Production',
        'development' => 'Development',
        'preview' => 'Preview',
    ];
@endphp

<x-app-layout :title="$site->name . ' settings'" :currentSite="$site">
    <x-page-header :title="$site->name . ' settings'" icon="lucide:settings" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Settings'],
    ]">
        <x-slot:meta>
            <span>Site-wide settings apply to every environment.</span>
        </x-slot:meta>
        <x-slot:actions>
            <x-button variant="secondary" icon="lucide:arrow-left" :href="route('sites.show', $site->slug)">Back to site</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr),340px] gap-6">
        <div class="space-y-5 min-w-0">
            <x-card title="Pilot Security Updates" subtitle="Automatically detect, prepare and test Drupal security updates.">
                <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="pilot_security_updates_enabled" value="0">
                    <label class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm">
                        <input type="checkbox" name="pilot_security_updates_enabled" value="1" @checked(old('pilot_security_updates_enabled', $site->pilot_security_updates_enabled))
                            class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        <span><span class="block font-semibold text-slate-900">Enabled</span><span class="mt-1 block leading-5 text-slate-600">Lifna Pilot
                                checks your project nightly for Composer security advisories. When an update is available, Pilot prepares the fix on an isolated
                                branch, tests it in a temporary environment and lets you know when it is ready to review.</span></span>
                    </label>
                    <x-button variant="primary" size="sm" icon="lucide:save">Save Pilot setting</x-button>
                </form>
            </x-card>

            <x-card title="Site details" subtitle="Change the display name shown in Lifna. The site URL stays the same.">
                <form method="POST" action="{{ route('sites.name.update', $site->slug) }}" class="space-y-4">
                    @csrf
                    @method('PATCH')
                    <label class="block">
                        <span class="block text-xs font-medium text-slate-600 mb-1">Site name</span>
                        <input type="text" name="site_name" value="{{ old('site_name', $site->name) }}" required maxlength="80"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        @error('site_name')
                            <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                        @enderror
                    </label>
                    <x-button variant="primary" size="sm" icon="lucide:save">Save site name</x-button>
                </form>
            </x-card>

            <x-card id="domains" title="Domains" subtitle="Production hostnames, DNS verification, and the default public URL.">
                <div class="space-y-4">
                    @if ($site->isFree())
                        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                            Activate Live before adding production domains.
                        </div>
                    @else
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
                            <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr),minmax(280px,0.9fr)] lg:items-start">
                                <div class="min-w-0">
                                    <p class="font-semibold text-slate-900">Point your DNS here</p>
                                    <p class="mt-1 text-xs leading-5 text-slate-500">
                                        For a subdomain, create a CNAME. For a root domain, use ALIAS, ANAME, or CNAME flattening.
                                    </p>
                                </div>
                                <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                                    <div class="grid grid-cols-[88px,minmax(0,1fr)] border-b border-slate-100 text-xs">
                                        <span class="bg-slate-50 px-3 py-2 font-semibold text-slate-500">Host</span>
                                        <code class="break-all px-3 py-2 font-mono text-slate-800">your-domain.com</code>
                                    </div>
                                    <div class="grid grid-cols-[88px,minmax(0,1fr)] border-b border-slate-100 text-xs">
                                        <span class="bg-slate-50 px-3 py-2 font-semibold text-slate-500">Type</span>
                                        <code class="px-3 py-2 font-mono text-slate-800">CNAME</code>
                                    </div>
                                    <div class="grid grid-cols-[88px,minmax(0,1fr)] text-xs">
                                        <span class="bg-slate-50 px-3 py-2 font-semibold text-slate-500">Value</span>
                                        <code class="break-all px-3 py-2 font-mono text-slate-800">{{ $customDomainTarget }}</code>
                                    </div>
                                </div>
                            </div>
                        </div>

                        @if ($siteDomains->isNotEmpty())
                            <div class="overflow-hidden rounded-xl border border-slate-200">
                                <div class="divide-y divide-slate-200">
                                    @foreach ($siteDomains as $domain)
                                        @php
                                            $dnsTone =
                                                ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][
                                                    $domain->domain_status
                                                ] ?? 'neutral';
                                            $sslTone =
                                                ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][
                                                    $domain->ssl_status
                                                ] ?? 'neutral';
                                            $relayTone =
                                                [
                                                    'verified' => 'success',
                                                    'pending' => 'warning',
                                                    'not_started' => 'warning',
                                                    'failed' => 'danger',
                                                ][$domain->resend_domain_status] ?? 'neutral';
                                            $relayStatus = $domain->resend_domain_status ?: 'not configured';
                                        @endphp
                                        <div class="bg-white p-4">
                                            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                                <div class="min-w-0 space-y-2">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <code
                                                            class="max-w-full truncate rounded bg-slate-100 px-2 py-1 text-xs text-slate-700">{{ $domain->domain }}</code>
                                                        @if ($domain->is_primary)
                                                            <x-badge tone="info">Default</x-badge>
                                                        @endif
                                                        <x-badge :tone="$dnsTone">DNS {{ ucfirst($domain->domain_status) }}</x-badge>
                                                        <x-badge :tone="$sslTone">SSL {{ ucfirst($domain->ssl_status) }}</x-badge>
                                                        <x-badge :tone="$relayTone">Email {{ str($relayStatus)->headline() }}</x-badge>
                                                    </div>
                                                    @if ($domain->check_error)
                                                        <p class="text-xs text-red-600">{{ $domain->check_error }}</p>
                                                    @endif
                                                    @if ($domain->resend_check_error)
                                                        <p class="text-xs text-red-600">{{ $domain->resend_check_error }}</p>
                                                    @endif
                                                    @if ($domain->last_checked_at)
                                                        <p class="text-xs text-slate-400">Last checked {{ $domain->last_checked_at->diffForHumans() }}</p>
                                                    @endif
                                                    @if ($domain->resend_last_checked_at)
                                                        <p class="text-xs text-slate-400">Email DNS checked
                                                            {{ $domain->resend_last_checked_at->diffForHumans() }}</p>
                                                    @endif
                                                </div>

                                                <div class="flex shrink-0 flex-wrap gap-2">
                                                    @if ($domain->id)
                                                        <form method="POST" action="{{ route('sites.domains.verify', [$site->slug, $domain->id]) }}">
                                                            @csrf
                                                            <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                                        </form>
                                                        @if ($domain->resend_domain_id)
                                                            <form method="POST"
                                                                action="{{ route('sites.domains.relay.verify', [$site->slug, $domain->id]) }}">
                                                                @csrf
                                                                <x-button variant="secondary" size="sm" icon="lucide:badge-check">Verify email</x-button>
                                                            </form>
                                                        @endif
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
                        @else
                            <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
                                No production domains configured.
                            </div>
                        @endif

                        <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="grid gap-3 sm:grid-cols-[minmax(0,1fr),auto]">
                            @csrf
                            <label class="block">
                                <span class="sr-only">Domain</span>
                                <input type="text" name="custom_domain" placeholder="www.example.com" required
                                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            </label>
                            <x-button variant="primary" size="sm" icon="lucide:plus">Add domain</x-button>
                        </form>
                    @endif
                </div>
            </x-card>

            <x-card title="Runtime" subtitle="The PHP version is site-wide and restarts provisioned environments when changed.">
                <div class="flex flex-wrap gap-2">
                    <x-badge tone="purple">PHP {{ $site->php_version }}</x-badge>
                </div>

                <details class="mt-4 rounded-xl border border-slate-200 bg-slate-50">
                    <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-slate-800">Change runtime</summary>
                    <form method="POST" action="{{ route('sites.runtime', $site->slug) }}" class="border-t border-slate-200 p-4 space-y-4">
                        @csrf
                        <label class="block">
                            <span class="block text-xs font-medium text-slate-600 mb-1">PHP version</span>
                            <select name="php_version"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                @foreach ($phpVersions as $version)
                                    <option value="{{ $version }}" @selected(old('php_version', $site->php_version) === $version)>PHP {{ $version }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex items-start gap-2 text-sm text-slate-700 cursor-pointer">
                            <input type="checkbox" name="confirm_runtime_change" value="1"
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span>Restart every provisioned environment on this site</span>
                        </label>
                        <label class="block">
                            <span class="block text-xs font-medium text-slate-600 mb-1">Type site slug to confirm</span>
                            <input type="text" name="confirm_site_slug" placeholder="{{ $site->slug }}"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                        </label>
                        <x-button variant="primary" size="sm">Save site runtime</x-button>
                    </form>
                </details>
            </x-card>

            <x-card title="Build commands" subtitle="Site build steps run during deploy for the environment types you choose.">
                <div class="space-y-4">
                    @if ($buildCommands->isNotEmpty())
                        <div class="space-y-3">
                            @foreach ($buildCommands as $buildCommand)
                                @php
                                    $selectedEnvironmentTypes = $buildCommand->environments ?: array_keys($environmentTypeOptions);
                                @endphp
                                <details class="rounded-xl border border-slate-200 bg-slate-50">
                                    <summary class="cursor-pointer list-none px-4 py-3">
                                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                            <div class="min-w-0 space-y-2">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="text-sm font-semibold text-slate-900">{{ $buildCommand->name }}</span>
                                                    <x-badge :tone="$buildCommand->enabled ? 'success' : 'neutral'">{{ $buildCommand->enabled ? 'Enabled' : 'Disabled' }}</x-badge>
                                                    <span class="text-xs text-slate-500">Order {{ $buildCommand->order }}</span>
                                                </div>
                                                <code
                                                    class="block max-w-full truncate rounded bg-white px-2 py-1 text-xs text-slate-700">{{ $buildCommand->command }}</code>
                                                <div class="flex flex-wrap gap-1">
                                                    @foreach ($selectedEnvironmentTypes as $type)
                                                        <x-badge tone="purple">{{ $environmentTypeOptions[$type] ?? ucfirst($type) }}</x-badge>
                                                    @endforeach
                                                </div>
                                            </div>
                                            <span
                                                class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-sm">
                                                <iconify-icon icon="lucide:pencil" class="text-sm"></iconify-icon>
                                                Edit current
                                            </span>
                                        </div>
                                    </summary>
                                    <div class="border-t border-slate-200 p-4">
                                        <form method="POST" action="{{ route('sites.build-commands.update', [$site->slug, $buildCommand->id]) }}"
                                            class="space-y-4">
                                            @csrf
                                            @method('PATCH')
                                            <div class="grid gap-3 lg:grid-cols-[1fr,2fr,88px]">
                                                <label class="block">
                                                    <span class="text-xs font-medium text-slate-600">Name</span>
                                                    <input type="text" name="name" value="{{ old('name', $buildCommand->name) }}"
                                                        class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                                </label>
                                                <label class="block">
                                                    <span class="text-xs font-medium text-slate-600">Command</span>
                                                    <input type="text" name="command" value="{{ old('command', $buildCommand->command) }}"
                                                        class="mt-1 w-full rounded-lg border-slate-300 font-mono text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                                </label>
                                                <label class="block">
                                                    <span class="text-xs font-medium text-slate-600">Order</span>
                                                    <input type="number" name="order" min="0" max="999"
                                                        value="{{ old('order', $buildCommand->order) }}"
                                                        class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                                </label>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-3">
                                                <input type="hidden" name="enabled" value="0">
                                                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                                    <input type="checkbox" name="enabled" value="1" @checked($buildCommand->enabled)
                                                        class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                    Enabled
                                                </label>
                                                @foreach ($environmentTypeOptions as $type => $label)
                                                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                                        <input type="checkbox" name="environments[]" value="{{ $type }}"
                                                            @checked(in_array($type, $selectedEnvironmentTypes, true))
                                                            class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                        {{ $label }}
                                                    </label>
                                                @endforeach
                                            </div>
                                            <div class="flex flex-wrap justify-end gap-2">
                                                <x-button variant="secondary" size="sm" icon="lucide:save">Save current</x-button>
                                            </div>
                                        </form>
                                        <form method="POST" action="{{ route('sites.build-commands.destroy', [$site->slug, $buildCommand->id]) }}"
                                            class="mt-2 flex justify-end" onsubmit="return confirm('Remove this build command?')">
                                            @csrf
                                            @method('DELETE')
                                            <x-button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-button>
                                        </form>
                                    </div>
                                </details>
                            @endforeach
                        </div>
                    @else
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
                            No build commands yet.
                        </div>
                    @endif

                    <details class="rounded-xl border border-dashed border-slate-300" @if ($buildCommands->isEmpty()) open @endif>
                        <summary class="cursor-pointer list-none px-4 py-3">
                            <span class="inline-flex items-center gap-2 text-sm font-semibold text-slate-800">
                                <iconify-icon icon="lucide:plus" class="text-base text-purple-700"></iconify-icon>
                                Add build command
                            </span>
                        </summary>
                        <form method="POST" action="{{ route('sites.build-commands.store', $site->slug) }}"
                            class="border-t border-slate-200 p-4 space-y-4">
                            @csrf
                            <div class="grid gap-3 lg:grid-cols-[1fr,2fr,88px]">
                                <label class="block">
                                    <span class="text-xs font-medium text-slate-600">Name</span>
                                    <input type="text" name="name" value="{{ old('name', 'Compile theme assets') }}"
                                        class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                </label>
                                <label class="block">
                                    <span class="text-xs font-medium text-slate-600">Command</span>
                                    <input type="text" name="command"
                                        value="{{ old('command', 'cd web/themes/custom/custom_theme && npm install && npm run css') }}"
                                        class="mt-1 w-full rounded-lg border-slate-300 font-mono text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                </label>
                                <label class="block">
                                    <span class="text-xs font-medium text-slate-600">Order</span>
                                    <input type="number" name="order" min="0" max="999" value="{{ old('order', 10) }}"
                                        class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                </label>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <input type="hidden" name="enabled" value="0">
                                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" name="enabled" value="1" checked
                                        class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                    Enabled
                                </label>
                                @foreach ($environmentTypeOptions as $type => $label)
                                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                        <input type="checkbox" name="environments[]" value="{{ $type }}" @checked($type === 'production')
                                            class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                        {{ $label }}
                                    </label>
                                @endforeach
                            </div>
                            <div class="flex justify-end">
                                <x-button variant="primary" size="sm" icon="lucide:plus">Add build command</x-button>
                            </div>
                        </form>
                    </details>
                </div>
            </x-card>

            <x-card id="database" title="Database" subtitle="Every environment uses Lifna-managed MariaDB storage.">
                <div class="flex flex-wrap gap-2">
                    <x-badge tone="success">MariaDB</x-badge>
                </div>

                <p class="mt-3 text-sm text-slate-600">This site uses a per-site MariaDB sidecar with isolated database credentials for each environment.</p>
            </x-card>

            <x-card id="add-ons" title="Add-ons" subtitle="Site-wide services are applied by restarting provisioned environments.">
                <form method="POST" action="{{ route('sites.addons', $site->slug) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="redis_enabled" value="0">
                    <label class="flex items-start gap-3 cursor-pointer rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                        <input type="checkbox" name="redis_enabled" value="1" @checked(old('redis_enabled', $site->redis_enabled))
                            class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        <span class="min-w-0">
                            <span class="block font-medium text-slate-900">Redis cache <span class="ml-1 text-xs text-emerald-700">free</span></span>
                            <span class="block text-xs text-slate-500 mt-0.5">Page and entity cache for faster Drupal responses.</span>
                        </span>
                    </label>
                    <x-button variant="primary" size="sm">Save add-ons</x-button>
                </form>
                <p class="mt-3 text-xs text-slate-500">Extra storage and higher plan limits are on the <a href="{{ route('sites.usage', $site->slug) }}#plan"
                        class="font-medium text-purple-700 hover:text-purple-900">Usage page</a>.</p>
            </x-card>

            <x-card id="cdn" title="Bunny CDN" subtitle="Per-site pull zone, cache purge, and visitor usage reporting.">
                <div class="space-y-4">
                    <div class="grid sm:grid-cols-2 gap-3 text-sm">
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                            <p class="text-xs font-medium text-slate-500">Status</p>
                            <p class="mt-1 font-semibold text-slate-900">{{ $site->hasBunnyCdn() ? 'Enabled' : 'Not enabled' }}</p>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                            <p class="text-xs font-medium text-slate-500">Origin</p>
                            <code class="mt-1 block truncate text-xs text-slate-800">{{ $bunnyOrigin }}</code>
                        </div>
                    </div>

                    @if ($site->hasBunnyCdn())
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <p class="text-xs font-medium text-slate-500">Bunny hostname</p>
                                    <code
                                        class="mt-1 block break-all rounded bg-white px-2 py-1 text-xs text-slate-800">{{ $site->bunny_cdn_hostname }}</code>
                                </div>
                                <div>
                                    <p class="text-xs font-medium text-slate-500">DNS target</p>
                                    <div class="mt-1 overflow-hidden rounded-lg border border-slate-200 bg-white text-xs">
                                        <div class="grid grid-cols-[72px,minmax(0,1fr)] border-b border-slate-100">
                                            <span class="bg-slate-50 px-2 py-1 font-semibold text-slate-500">Host</span>
                                            <code class="break-all px-2 py-1 text-slate-800">{{ $site->custom_domain ?: 'cdn.example.com' }}</code>
                                        </div>
                                        <div class="grid grid-cols-[72px,minmax(0,1fr)] border-b border-slate-100">
                                            <span class="bg-slate-50 px-2 py-1 font-semibold text-slate-500">Type</span>
                                            <code class="px-2 py-1 text-slate-800">CNAME</code>
                                        </div>
                                        <div class="grid grid-cols-[72px,minmax(0,1fr)]">
                                            <span class="bg-slate-50 px-2 py-1 font-semibold text-slate-500">Value</span>
                                            <code class="break-all px-2 py-1 text-slate-800">{{ $site->bunnyDnsTarget() }}</code>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            @if ($site->bunny_last_synced_at)
                                <p class="mt-3 text-xs text-slate-500">Last synced {{ $site->bunny_last_synced_at->diffForHumans() }}</p>
                            @endif
                        </div>

                        @if ($site->bunny_last_error)
                            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                                {{ $site->bunny_last_error }}
                            </div>
                        @endif

                        <form method="POST" action="{{ route('sites.cdn.purge', $site->slug) }}">
                            @csrf
                            <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Purge Bunny cache</x-button>
                        </form>
                    @else
                        @if ($bunnyConfigured)
                            <form method="POST" action="{{ route('sites.cdn.enable', $site->slug) }}">
                                @csrf
                                <x-button variant="primary" size="sm" icon="lucide:cloud">Enable Bunny CDN</x-button>
                            </form>
                        @else
                            <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
                                Bunny CDN is not configured on this Lifna install.
                            </div>
                        @endif
                    @endif
                </div>
            </x-card>

            <x-card title="Outgoing email" subtitle="Control whether Drupal can send mail, then choose the relay configuration.">
                @php
                    $relaySenderDomain = $site->relaySenderSiteDomain($site->relay_from_address);
                    $relaySenderDomain ??= $site->domains->first(fn($domain) => filled($domain->resend_domain_id) || filled($domain->resend_dns_records));
                @endphp
                <form method="POST" action="{{ route('sites.email.save', $site->slug) }}" class="space-y-5">
                    @csrf
                    @php
                        $emailMode = old('mode', $site->email_use_platform_relay ? 'platform' : 'custom');
                    @endphp
                    <input type="hidden" name="email_sending_enabled" value="0">
                    <label class="flex items-start gap-3 text-sm cursor-pointer rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <input type="checkbox" name="email_sending_enabled" value="1" @checked(old('email_sending_enabled', $site->email_sending_enabled))
                            class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        <span>
                            <span class="block font-medium text-slate-900">Allow this site to send email</span>
                            <span class="block text-xs text-slate-500 mt-0.5">When disabled, Drupal mail is captured and not delivered.</span>
                        </span>
                    </label>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <label class="flex items-start gap-3 rounded-xl border border-slate-200 px-4 py-3 cursor-pointer">
                            <input type="radio" name="mode" value="platform" @checked($emailMode === 'platform')
                                class="mt-1 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="block font-medium text-slate-900">Lifna relay</span>
                                <span class="block text-xs text-slate-500 mt-0.5">{{ number_format(config('lifna.platform_smtp.monthly_quota')) }}
                                    emails/month included.</span>
                            </span>
                        </label>
                        <label class="flex items-start gap-3 rounded-xl border border-slate-200 px-4 py-3 cursor-pointer">
                            <input type="radio" name="mode" value="custom" @checked($emailMode === 'custom')
                                class="mt-1 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="block font-medium text-slate-900">Custom SMTP</span>
                                <span class="block text-xs text-slate-500 mt-0.5">Use your own provider.</span>
                            </span>
                        </label>
                    </div>

                    <div data-email-platform-details class="rounded-xl border border-slate-200 p-4 space-y-4 {{ $emailMode === 'platform' ? '' : 'hidden' }}">
                        <h3 class="text-sm font-semibold text-slate-900">Lifna relay sender</h3>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">From address</span>
                                <input type="email" name="relay_from_address" value="{{ old('relay_from_address', $site->relay_from_address) }}"
                                    placeholder="{{ config('lifna.platform_smtp.from_address') }}"
                                    class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                                <span class="block text-xs text-slate-500 mt-1">Use a verified domain on this site, or leave blank for the default Lifna
                                    sender.</span>
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">From name</span>
                                <input type="text" name="relay_from_name" value="{{ old('relay_from_name', $site->relay_from_name) }}"
                                    placeholder="{{ $site->name }}" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                            </label>
                        </div>
                    </div>

                    <div data-email-custom-details class="rounded-xl border border-slate-200 p-4 space-y-4 {{ $emailMode === 'custom' ? '' : 'hidden' }}">
                        <h3 class="text-sm font-semibold text-slate-900">Custom SMTP details</h3>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">Host</span>
                                <input type="text" name="smtp_host" value="{{ old('smtp_host', $site->smtp_host) }}" placeholder="smtp.example.com"
                                    class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">Port</span>
                                <input type="number" name="smtp_port" value="{{ old('smtp_port', $site->smtp_port ?: 587) }}"
                                    class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">Username</span>
                                <input type="text" name="smtp_username" value="{{ old('smtp_username', $site->smtp_username) }}" autocomplete="off"
                                    class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">Password</span>
                                <input type="password" name="smtp_password"
                                    placeholder="{{ $site->smtp_password ? 'Leave blank to keep current password' : '' }}" autocomplete="new-password"
                                    class="w-full rounded-lg border-slate-300 shadow-sm text-sm font-mono">
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">Encryption</span>
                                <select name="smtp_encryption" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                                    @foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL/TLS', 'none' => 'None'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('smtp_encryption', $site->smtp_encryption ?: 'tls') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-slate-600 mb-1">From address</span>
                                <input type="email" name="smtp_from_address" value="{{ old('smtp_from_address', $site->smtp_from_address) }}"
                                    placeholder="noreply@example.com" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                            </label>
                            <label class="block sm:col-span-2">
                                <span class="block text-xs font-medium text-slate-600 mb-1">From name</span>
                                <input type="text" name="smtp_from_name" value="{{ old('smtp_from_name', $site->smtp_from_name) }}"
                                    placeholder="{{ $site->name }}" class="w-full rounded-lg border-slate-300 shadow-sm text-sm">
                            </label>
                        </div>
                    </div>

                    <x-button variant="primary" size="sm">Save email settings</x-button>
                </form>
                @if ($site->email_use_platform_relay && $relaySenderDomain)
                    <div class="mt-5 rounded-xl border border-slate-200 p-4 space-y-4">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div class="space-y-1">
                                <h3 class="text-sm font-semibold text-slate-900">Lifna relay DNS</h3>
                                <p class="text-xs text-slate-500">
                                    Add these records for <code class="font-mono">{{ $relaySenderDomain->domain }}</code>, then use Verify email in the domain
                                    list above.
                                </p>
                                @if ($relaySenderDomain->resend_check_error)
                                    <p class="text-xs text-red-600">{{ $relaySenderDomain->resend_check_error }}</p>
                                @endif
                                @if ($relaySenderDomain->resend_last_checked_at)
                                    <p class="text-xs text-slate-400">Email DNS checked {{ $relaySenderDomain->resend_last_checked_at->diffForHumans() }}</p>
                                @endif
                            </div>
                            <form method="POST" action="{{ route('sites.domains.relay.setup', [$site->slug, $relaySenderDomain->id]) }}">
                                @csrf
                                <x-button variant="secondary" size="sm" icon="lucide:mail-check">Email DNS</x-button>
                            </form>
                        </div>

                        @if ($relaySenderDomain->resend_dns_records)
                            <div class="overflow-hidden rounded-lg border border-slate-200">
                                <div
                                    class="grid grid-cols-[88px_minmax(120px,1fr)_minmax(180px,2fr)_96px] gap-2 bg-slate-50 px-3 py-2 text-xs font-medium text-slate-500">
                                    <span>Type</span>
                                    <span>Name</span>
                                    <span>Value</span>
                                    <span>Status</span>
                                </div>
                                <div class="divide-y divide-slate-200 bg-white">
                                    @foreach ($relaySenderDomain->resend_dns_records as $record)
                                        <div class="grid grid-cols-[88px_minmax(120px,1fr)_minmax(180px,2fr)_96px] gap-2 px-3 py-2 text-xs text-slate-700">
                                            <code class="font-mono">{{ $record['type'] ?? 'TXT' }}</code>
                                            <code class="break-all font-mono">{{ $record['name'] ?? '@' }}</code>
                                            <code class="break-all font-mono">
                                                @if (($record['priority'] ?? null) !== null)
                                                    {{ $record['priority'] }}
                                                @endif
                                                {{ $record['value'] ?? '' }}
                                            </code>
                                            <span>{{ str($record['status'] ?? 'pending')->headline() }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                @endif
                <script>
                    document.addEventListener('DOMContentLoaded', () => {
                        const platformDetails = document.querySelector('[data-email-platform-details]');
                        const details = document.querySelector('[data-email-custom-details]');
                        const radios = document.querySelectorAll('input[name="mode"]');
                        const syncEmailMode = () => {
                            const selected = document.querySelector('input[name="mode"]:checked')?.value;
                            platformDetails?.classList.toggle('hidden', selected !== 'platform');
                            details?.classList.toggle('hidden', selected !== 'custom');
                        };

                        radios.forEach(radio => radio.addEventListener('change', syncEmailMode));
                        syncEmailMode();
                    });
                </script>
            </x-card>

            <x-card title="Access and search visibility" subtitle="Control crawler indexing and restrict who can view tenant sites.">
                <form method="POST" action="{{ route('sites.access.save', $site->slug) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="hide_from_search_engines" value="0">
                    <label class="flex items-start gap-3 text-sm cursor-pointer rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <input type="checkbox" name="hide_from_search_engines" value="1" @checked(old('hide_from_search_engines', $site->hide_from_search_engines))
                            class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        <span>
                            <span class="block font-medium text-slate-900">Hide this site from search engines</span>
                            <span class="block text-xs text-slate-500 mt-0.5">Adds a no-index HTTP header across all environments.</span>
                        </span>
                    </label>

                    <label class="block">
                        <span class="block text-sm font-medium text-slate-900 mb-1">Allowed viewer IPs</span>
                        <textarea name="access_allowed_ips" rows="5" placeholder="203.0.113.10&#10;198.51.100.0/24"
                            class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">{{ $accessAllowedIpsText }}</textarea>
                        <span class="block text-xs text-slate-500 mt-1">Leave blank for public access. Supports IPv4, IPv6, and CIDR ranges.</span>
                    </label>

                    <x-button variant="primary" size="sm">Save access settings</x-button>
                </form>
            </x-card>
        </div>

        <aside class="space-y-5">
            <x-card title="Current state">
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Runtime</dt>
                        <dd class="font-medium text-slate-900">PHP {{ $site->php_version }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Database</dt>
                        <dd class="font-medium text-slate-900">MariaDB</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Redis</dt>
                        <dd class="font-medium text-slate-900">{{ $site->redis_enabled ? 'Enabled' : 'Off' }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">CDN</dt>
                        <dd class="font-medium text-slate-900">{{ $site->hasBunnyCdn() ? 'Bunny' : 'Off' }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Email</dt>
                        <dd class="font-medium text-slate-900">{{ $site->email_sending_enabled ? 'Enabled' : 'Disabled' }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Search</dt>
                        <dd class="font-medium text-slate-900">{{ $site->hide_from_search_engines ? 'Hidden' : 'Indexable' }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Access</dt>
                        <dd class="font-medium text-slate-900">{{ count($site->accessAllowedIps()) ? 'Restricted' : 'Public' }}</dd>
                    </div>
                </dl>
            </x-card>

        </aside>
    </div>

    @if ($site->isFree())
        <x-confirm-modal id="plan-modal-{{ $site->slug }}" title="Activate your Live site plan"
            message="Unlock MariaDB, custom domains, and all production features." confirmLabel="Activate — £25/mo" confirmTone="primary"
            cancelLabel="Maybe later" :action="route('sites.billing.activate', $site->slug)">
            <x-slot:extra>
                <ul class="space-y-1.5 text-sm text-slate-700">
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        MariaDB database</li>
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        Custom domain + SSL</li>
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        20,000 visits/month</li>
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                        5 GB storage</li>
                </ul>
            </x-slot:extra>
        </x-confirm-modal>
    @endif
</x-app-layout>
