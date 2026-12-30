<section id="settings" aria-labelledby="settings-h" class="max-w-4xl scroll-mt-24" data-environment-settings>
    <h2 id="settings-h" class="text-sm font-semibold text-fg">Environment settings</h2>
    <p class="mb-3 text-xs text-fg-muted">These apply to {{ $env->label() }} only.</p>
    <x-lifna::card>
        <div class="divide-y divide-line">
            <div class="{{ $settingRow }}" data-setting="deploy-mode">
                <div class="min-w-0 max-w-xl">
                    <h3 class="text-sm font-medium text-fg">Releases</h3>
                    <p class="text-xs text-fg-muted">
                        {{ $isManualDeploy ? 'Pushes to ' . $env->branch . ' wait until someone releases them.' : 'Every push to ' . $env->branch . ' is deployed straight away.' }}
                    </p>
                </div>
                <form method="POST" action="{{ route('deployments.deploy-mode', [$site->slug, $env->slug]) }}" class="flex shrink-0 gap-2">
                    @csrf
                    <x-lifna::button size="sm" :icon="$isManualDeploy ? null : 'lucide:check'" variant="secondary" :type="$isManualDeploy ? 'submit' : 'button'" name="deploy_mode" value="auto"
                        aria-pressed="{{ $isManualDeploy ? 'false' : 'true' }}" :disabled="!$canEdit">On every push</x-lifna::button>
                    <x-lifna::button size="sm" :icon="$isManualDeploy ? 'lucide:check' : null" variant="secondary" :type="$isManualDeploy ? 'button' : 'submit'" name="deploy_mode" value="manual"
                        aria-pressed="{{ $isManualDeploy ? 'true' : 'false' }}" :disabled="!$canEdit">Manual</x-lifna::button>
                </form>
            </div>

            @unless ($env->isProduction())
                <div class="{{ $settingRow }}" data-setting="parent">
                    <div class="min-w-0 max-w-xl">
                        <h3 class="text-sm font-medium text-fg"><label for="parent-environment">Copied from</label></h3>
                        <p class="text-xs text-fg-muted">Where {{ $env->label() }} inherits variables and commands from.</p>
                    </div>
                    <form method="POST" action="{{ route('environments.parent', [$site->slug, $env->slug]) }}" class="flex shrink-0 gap-2 sm:w-56">
                        @csrf
                        <x-lifna::select id="parent-environment" name="source" data-auto-submit :disabled="!$canEdit">
                            @if (!$env->source)
                                <option value="" selected disabled>Choose an environment</option>
                            @endif
                            @foreach ($parentOptions as $option)
                                <option value="{{ $option->slug }}" @selected($env->source_environment_id === $option->id)>{{ $option->label() }}</option>
                            @endforeach
                        </x-lifna::select>
                        <x-lifna::button variant="secondary" size="sm" type="submit" data-auto-submit-fallback>Save</x-lifna::button>
                    </form>
                </div>
            @endunless

            <div class="{{ $settingRow }}" data-setting="php-version">
                <div class="min-w-0 max-w-xl">
                    <h3 class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">PHP version
                        @if ($phpEndsSoon)
                            <x-lifna::badge tone="warning" icon="lucide:clock">Ends soon</x-lifna::badge>
                        @endif
                    </h3>
                    <p class="text-xs text-fg-muted">Switching restarts {{ $env->label() }}. Other environments keep their own version.</p>
                    @error('php_version')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex shrink-0 flex-wrap gap-2" role="group" aria-label="PHP version">
                    @foreach ($phpVersions as $version)
                        @php
                            $isCurrentPhp = $version === $currentPhp;
                            $phpLabel = 'PHP ' . $version;
                        @endphp
                        <x-lifna::button size="sm" :icon="$isCurrentPhp ? 'lucide:check' : null" variant="secondary" type="button"
                            aria-pressed="{{ $isCurrentPhp ? 'true' : 'false' }}" :disabled="!$canEdit" :onclick="$isCurrentPhp ? null : 'openConfirmModal(\'confirm-php-' . str_replace('.', '-', $version) . '\')'">{{ $phpLabel }}</x-lifna::button>
                    @endforeach
                </div>
            </div>

            @unless ($env->isProduction())
                <div class="{{ $settingRow }}" data-setting="custom-domain">
                    <div class="min-w-0 max-w-xl">
                        <h3 class="text-sm font-medium text-fg">Custom domain</h3>
                        @if ($hasCustomDomain && $env->domain_status !== 'verified')
                            <p class="text-xs text-fg-muted">Point a CNAME for <code class="font-mono">{{ $env->custom_domain }}</code> at <code
                                    class="font-mono">{{ $customDomainTarget }}</code>, then verify.</p>
                            @if (filled($env->domain_check_error))
                                <p class="mt-1 text-sm text-danger-fg">{{ $env->domain_check_error }}</p>
                            @endif
                        @elseif ($hasCustomDomain)
                            <p class="text-xs text-fg-muted">{{ $env->label() }} is reached at {{ $env->custom_domain }}.</p>
                        @else
                            <p class="text-xs text-fg-muted">None. {{ $env->label() }} is reached at {{ $customDomainTarget }}.</p>
                        @endif
                    </div>
                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        @if ($hasCustomDomain)
                            <x-lifna::badge :tone="$env->domain_status === 'verified' ? 'success' : 'warning'">DNS {{ $env->domain_status }}</x-lifna::badge>
                            @if ($canEdit && $env->domain_status !== 'verified')
                                <form method="POST" action="{{ route('environments.domain.verify', [$site->slug, $env->slug]) }}">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" type="submit" icon="lucide:refresh-cw">Verify</x-lifna::button>
                                </form>
                            @endif
                            @if ($canEdit)
                                <x-lifna::button size="sm" variant="ghost" type="button"
                                    onclick="openConfirmModal('remove-env-domain')">Remove…</x-lifna::button>
                            @endif
                        @elseif ($canEdit)
                            <form method="POST" action="{{ route('environments.domain', [$site->slug, $env->slug]) }}" class="flex w-full gap-2 sm:w-auto">
                                @csrf
                                <label for="custom-domain" class="sr-only">Custom domain</label>
                                <x-lifna::input id="custom-domain" name="custom_domain" placeholder="staging.example.com" required class="sm:w-56" />
                                <x-lifna::button size="sm" variant="secondary" type="submit" class="shrink-0">Add domain</x-lifna::button>
                            </form>
                        @endif
                    </div>
                </div>
            @endunless

        </div>
    </x-lifna::card>

    @if ($canEdit)
        @php
            $siteSettings = [
                ['variables', 'lucide:key-round', 'Variables and secrets', 'API keys and other values this environment runs with.'],
                ['workers', 'lucide:cog', 'Workers and jobs', 'Background workers and scheduled commands.'],
                ['build', 'lucide:hammer', 'Build and deploy', 'The commands that run on every deploy.'],
            ];
        @endphp
        <h2 class="mb-3 mt-8 text-sm font-semibold text-fg">More settings for {{ $env->label() }}</h2>
        <ul class="divide-y divide-line rounded-card border border-line bg-surface" data-environment-site-settings>
            @foreach ($siteSettings as [$settingTab, $settingIcon, $settingLabel, $settingHint])
                <li><a href="{{ $settingsLink($settingTab) }}"
                        class="flex items-center gap-3 px-4 py-3 first:rounded-t-card last:rounded-b-card hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                        <iconify-icon icon="{{ $settingIcon }}" class="text-fg-muted" aria-hidden="true"></iconify-icon>
                        <span class="min-w-0 flex-1"><span class="block text-sm font-medium text-fg">{{ $settingLabel }}</span>
                            <span class="block text-xs text-fg-muted">{{ $settingHint }}</span></span>
                        <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle" aria-hidden="true"></iconify-icon>
                    </a></li>
            @endforeach
        </ul>
    @endif

    @if (!$env->isProduction() && $canEdit)
        <h2 class="mb-3 mt-8 text-sm font-semibold text-fg">Danger zone</h2>
        <div class="flex flex-col gap-3 rounded-card border border-danger/30 bg-surface p-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8"
            data-environment-danger>
            <div class="min-w-0 max-w-xl">
                <h3 class="text-sm font-medium text-fg">Delete {{ $env->label() }}</h3>
                <p class="text-xs text-fg-muted">Takes {{ $env->label() }} offline and removes it, with its database and files. Production is not affected.
                </p>
            </div>
            <x-lifna::button size="sm" variant="danger" type="button" class="shrink-0" onclick="openConfirmModal('delete-env')">Delete
                {{ $env->label() }}…</x-lifna::button>
        </div>
    @endif
</section>

@if ($canEdit)
    @php
        $phpWarning =
            $env->label() .
            ' restarts on the new version. Check your modules support it first.' .
            ($phpEndsSoon ? " You can't switch back to PHP {$currentPhp} afterwards." : '');
        $deleteMessage = $env->label() . " goes offline and is removed with its database and files. This can't be undone.";
        $sanitizeMessage = "Emails, passwords and other personal data in the database are scrubbed. This can't be undone.";
    @endphp
    @foreach ($phpVersions as $version)
        @continue($version === $currentPhp)
        <x-lifna::confirm-modal :id="'confirm-php-' . str_replace('.', '-', $version)" :title="'Switch ' . $env->label() . ' to PHP ' . $version . '?'" :message="$phpWarning" :confirmLabel="'Switch to PHP ' . $version" confirmTone="warning" :action="route('environments.php', [$site->slug, $env->slug])">
            <x-slot:form>
                <input type="hidden" name="php_version" value="{{ $version }}">
                <input type="hidden" name="confirm_runtime_change" value="1">
            </x-slot:form>
        </x-lifna::confirm-modal>
    @endforeach
    @unless ($env->isProduction())
        <x-lifna::confirm-modal id="sanitize-env" :title="'Remove personal data from ' . $env->label() . '?'" :message="$sanitizeMessage" confirmLabel="Remove personal data" confirmTone="warning"
            :action="route('environments.sanitize', [$site->slug, $env->slug])" />
        <x-lifna::confirm-modal id="delete-env" :title="'Delete ' . $env->label() . '?'" :message="$deleteMessage" :confirmLabel="'Delete ' . $env->label()" confirmTone="danger" :action="route('environments.destroy', [$site->slug, $env->slug])" method="DELETE">
            <x-slot:form>
                <x-confirm-name id="delete-env-name" what="environment name" :name="$env->label()" />
            </x-slot:form>
        </x-lifna::confirm-modal>
        @if ($hasCustomDomain)
            <x-lifna::confirm-modal id="remove-env-domain" :title="'Remove ' . $env->custom_domain . '?'" :message="$env->label() . ' goes back to ' . $customDomainTarget . '.'" confirmLabel="Remove domain" confirmTone="danger"
                :action="route('environments.domain.remove', [$site->slug, $env->slug])" method="DELETE" />
        @endif
    @endunless
@endif
