<x-app-layout :title="$site->name . ' · ' . $env->name . ' · Settings'" :currentSite="$site">
    @php
        $isManualDeploy = $env->isManualDeploy();
        $isProduction = $env->isProduction();
        $phpVersion = $env->php_version ?: $site->php_version;
        $phpEndsSoon = in_array($site->php_version, config('lifna.legacy_php_versions', []), true);
        $hasCustomDomain = filled($env->custom_domain);
        $dnsTone = ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$env->domain_status] ?? 'neutral';
        $sslTone = ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$env->ssl_status] ?? 'neutral';
        $customDomainTarget = parse_url((string) $env->url, PHP_URL_HOST);

        $row = 'flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8';
        $rowText = 'min-w-0 max-w-xl';
        $rowLabel = 'flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-900';
        $rowHelp = 'mt-0.5 text-sm text-slate-500';
        $rowControl = 'flex shrink-0 flex-wrap items-center gap-2 sm:justify-end';
        $segment =
            'inline-flex min-h-8 items-center gap-1.5 rounded-md px-3 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-purple-500 disabled:cursor-not-allowed';
        $segmentOn = 'bg-white text-slate-950 shadow-sm ring-1 ring-slate-200';
        $segmentOff = 'text-slate-500 hover:text-slate-900 disabled:hover:text-slate-500';
        $select = 'block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700 sm:w-56';
    @endphp

    <x-page-header title="Settings" icon="lucide:sliders-horizontal" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
        ['label' => 'Settings'],
    ]">
        <x-slot:meta><span>How <span class="font-medium text-slate-700">{{ $env->name }}</span> deploys and runs.</span></x-slot:meta>
    </x-page-header>

    @include('environments.partials.settings-open', ['current' => 'general'])

    @unless ($canEdit)
        <x-alert tone="info" class="mb-6">Only the site owner and agency admins can change these settings.</x-alert>
    @endunless

    <div class="max-w-4xl space-y-6 pb-12" data-environment-settings>
        <x-card id="general" class="scroll-mt-6" title="General" :subtitle="ucfirst($env->type) . ' · deploys from the ' . $env->branch . ' branch'" padding="p-0">
            <div class="divide-y divide-slate-100 border-t border-slate-100">
                <div class="{{ $row }}" data-setting="deploy-mode">
                    <div class="{{ $rowText }}">
                        <h3 class="{{ $rowLabel }}">Deploys</h3>
                        <p class="{{ $rowHelp }}">
                            {{ $isManualDeploy ? 'Pushes to' : 'Every push to' }}
                            <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $env->branch }}</code>
                            {{ $isManualDeploy ? 'wait in a queue until someone deploys them.' : 'goes live straight away.' }}
                        </p>
                    </div>
                    <form method="POST" action="{{ route('deployments.deploy-mode', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}">
                        @csrf
                        <div class="inline-flex rounded-lg bg-slate-100 p-1" role="group" aria-label="Deploy mode">
                            <button type="submit" name="deploy_mode" value="auto" aria-pressed="{{ $isManualDeploy ? 'false' : 'true' }}"
                                class="{{ $segment }} {{ $isManualDeploy ? $segmentOff : $segmentOn }}" @disabled(!$canEdit || !$isManualDeploy)>
                                <iconify-icon icon="lucide:zap" class="text-sm"></iconify-icon>
                                Automatic
                            </button>
                            <button type="submit" name="deploy_mode" value="manual" aria-pressed="{{ $isManualDeploy ? 'true' : 'false' }}"
                                class="{{ $segment }} {{ $isManualDeploy ? $segmentOn : $segmentOff }}" @disabled(!$canEdit || $isManualDeploy)>
                                <iconify-icon icon="lucide:hand" class="text-sm"></iconify-icon>
                                Manual
                            </button>
                        </div>
                    </form>
                </div>

                @unless ($isProduction)
                    <div class="{{ $row }}" data-setting="parent">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">Branches from</h3>
                            <p class="{{ $rowHelp }}">Where {{ $env->name }} inherits variables from. Production sits at the top.</p>
                        </div>
                        <form method="POST" action="{{ route('environments.parent', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}">
                            @csrf
                            <label for="parent-environment" class="sr-only">Parent environment</label>
                            <select id="parent-environment" name="source" class="{{ $select }}" onchange="this.form.requestSubmit()"
                                @disabled(!$canEdit)>
                                @if (!$env->source)
                                    <option value="" selected disabled>Choose an environment</option>
                                @endif
                                @foreach ($parentOptions as $option)
                                    <option value="{{ $option->slug }}" @selected($env->source_environment_id === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                            <noscript><x-button variant="secondary" size="sm">Save</x-button></noscript>
                        </form>
                    </div>
                @endunless

            </div>
        </x-card>

        <x-card id="runtime" title="PHP version" subtitle="Shared by every environment on this site, so they all run the same PHP." padding="p-0">
            <div class="border-t border-slate-100" data-setting="php-version">
                <div class="{{ $row }}">
                    <div class="{{ $rowControl }} sm:justify-start">
                        <x-badge tone="purple">PHP {{ $phpVersion }}</x-badge>
                        @if ($phpEndsSoon)
                            <x-badge tone="warning" icon="lucide:clock">Ends soon</x-badge>
                        @endif
                    </div>
                </div>
                @if ($canEdit)
                    <details class="border-t border-slate-100" @if ($errors->hasAny(['php_version', 'confirm_runtime_change', 'confirm_site_slug'])) open @endif>
                        <summary class="cursor-pointer px-5 py-3 text-sm font-semibold text-purple-700 hover:text-purple-900">Change PHP version</summary>
                        <form method="POST" action="{{ route('sites.runtime', $site->slug) }}"
                            class="space-y-4 border-t border-slate-100 bg-slate-50 px-5 py-4">
                            @csrf
                            <div>
                                <label for="php-version" class="mb-1 block text-xs font-medium text-slate-600">PHP version</label>
                                <select id="php-version" name="php_version" class="{{ $select }}">
                                    @foreach ($phpVersions as $version)
                                        <option value="{{ $version }}" @selected(old('php_version', $site->php_version) === $version)>PHP {{ $version }}</option>
                                    @endforeach
                                </select>
                                @error('php_version')
                                    <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                                @enderror
                            </div>
                            <label class="flex cursor-pointer items-start gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="confirm_runtime_change" value="1"
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span>Restart every environment on this site</span>
                            </label>
                            @error('confirm_runtime_change')
                                <span class="block text-xs text-red-600">{{ $message }}</span>
                            @enderror
                            <div>
                                <label for="confirm-site-slug" class="mb-1 block text-xs font-medium text-slate-600">Type <code
                                        class="font-mono">{{ $site->slug }}</code> to confirm</label>
                                <input id="confirm-site-slug" type="text" name="confirm_site_slug" placeholder="{{ $site->slug }}"
                                    class="{{ $select }} font-mono">
                                @error('confirm_site_slug')
                                    <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                                @enderror
                            </div>
                            <x-button variant="primary" size="sm">Save PHP version</x-button>
                        </form>
                    </details>
                @endif
            </div>
        </x-card>

        @unless ($isProduction)
            <x-card id="custom-domain" class="scroll-mt-6" title="Domain" :subtitle="'How people reach ' . $env->name . '.'" padding="p-0">
                <div class="divide-y divide-slate-100 border-t border-slate-100">
                    <div class="{{ $row }}" data-setting="custom-domain">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">Custom domain</h3>
                            @if ($hasCustomDomain && $env->domain_status !== 'verified')
                                <p class="{{ $rowHelp }}">Point a CNAME for <code
                                        class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $env->custom_domain }}</code> at
                                    <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $customDomainTarget }}</code>, then
                                    verify.
                                </p>
                                @if (filled($env->domain_check_error))
                                    <p class="mt-1 text-sm text-red-600">{{ $env->domain_check_error }}</p>
                                @endif
                            @else
                                <p class="{{ $rowHelp }}">A memorable address for testing or sharing with stakeholders.</p>
                            @endif
                        </div>
                        <div class="{{ $rowControl }}">
                            @if ($hasCustomDomain)
                                <code class="max-w-[16rem] truncate font-mono text-sm text-slate-700">{{ $env->custom_domain }}</code>
                                <x-badge :tone="$dnsTone">DNS {{ ucfirst($env->domain_status) }}</x-badge>
                                <x-badge :tone="$sslTone">SSL {{ ucfirst($env->ssl_status) }}</x-badge>
                                @if ($canEdit)
                                    @if ($env->domain_status !== 'verified')
                                        <form method="POST" action="{{ route('environments.domain.verify', [$site->slug, $env->slug]) }}">
                                            @csrf
                                            <x-button variant="secondary" size="sm" icon="lucide:refresh-cw">Verify</x-button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('environments.domain.remove', [$site->slug, $env->slug]) }}"
                                        onsubmit="return confirm(@js('Remove the custom domain from ' . $env->name . '?'))">
                                        @csrf @method('DELETE')
                                        <x-button variant="ghost" size="sm">Remove</x-button>
                                    </form>
                                @endif
                            @elseif ($canEdit)
                                <form method="POST" action="{{ route('environments.domain', [$site->slug, $env->slug]) }}" class="flex w-full gap-2 sm:w-auto">
                                    @csrf
                                    <label for="custom-domain" class="sr-only">Custom domain</label>
                                    <x-input id="custom-domain" name="custom_domain" placeholder="staging.example.com" required class="sm:w-56" />
                                    <x-button variant="secondary" size="sm" class="shrink-0">Add</x-button>
                                </form>
                            @else
                                <span class="text-sm text-slate-500">None</span>
                            @endif
                        </div>
                    </div>
                </div>
            </x-card>

        @endunless

        @if (!$isProduction && $canEdit)
            <x-card id="danger-zone" class="scroll-mt-6" title="Danger zone" tone="danger" padding="p-0">
                <div class="divide-y divide-red-100 border-t border-red-100">
                    <div class="{{ $row }}">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">Sanitize database</h3>
                            <p class="{{ $rowHelp }}">Scrub personal data from {{ $env->name }}'s database. This can't be undone.</p>
                        </div>
                        <form method="POST" action="{{ route('environments.sanitize', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}"
                            onsubmit="return confirm(@js('Sanitize ' . $env->name . '? This scrubs personal data from the database and cannot be undone.'))">
                            @csrf
                            <x-button variant="secondary" size="sm" icon="lucide:shield-check">Sanitize</x-button>
                        </form>
                    </div>
                    <div class="{{ $row }}">
                        <div class="{{ $rowText }}">
                            <h3 class="{{ $rowLabel }}">Delete environment</h3>
                            <p class="{{ $rowHelp }}">Takes {{ $env->name }} offline and removes it from this site. This can't be undone.</p>
                        </div>
                        <form method="POST" action="{{ route('environments.destroy', [$site->slug, $env->slug]) }}" class="{{ $rowControl }}"
                            onsubmit="return confirm(@js('Delete ' . $env->name . '? This cannot be undone.'))">
                            @csrf @method('DELETE')
                            <x-button variant="danger" size="sm" icon="lucide:trash-2">Delete</x-button>
                        </form>
                    </div>
                </div>
            </x-card>
        @endif
    </div>

    @include('environments.partials.settings-close')
</x-app-layout>
