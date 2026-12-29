{{-- Outgoing email: whether it is on, then the numbered steps to set it up, each in its own card. --}}
@php
    $emailMode = old('mode', $site->email_use_platform_relay ? 'platform' : 'custom');
    $sendingDomains = $site->sendingDomains;
    $selectedSendingDomainId = (int) old('sending_domain_id', $site->sending_domain_id ?? $sendingDomains->first()?->id);
    $selectedSendingDomain = $sendingDomains->firstWhere('id', $selectedSendingDomainId);
    $relayFromLocal = old(
        'relay_from_local',
        $site->relay_from_address && $selectedSendingDomain && str_ends_with($site->relay_from_address, '@' . $selectedSendingDomain->domain)
            ? strstr($site->relay_from_address, '@', true)
            : 'hello',
    );
    $suggestedSendingDomain = 'notifications.' . ($site->custom_domain ? preg_replace('/^www\./', '', $site->custom_domain) : 'example.com');
    $sendingAs = $site->relayFromName() . ' <' . $site->relayFromAddress() . '>';
    $emailStatus = match (true) {
        !$site->email_sending_enabled => [
            'tone' => 'neutral',
            'title' => 'Email is off',
            'detail' => "Drupal's emails are kept back and never delivered.",
        ],
        !$site->email_use_platform_relay => [
            'tone' => 'success',
            'title' => 'Sending through your own SMTP server',
            'detail' => $site->smtp_host ?: null,
        ],
        $site->relaySenderReady() => [
            'tone' => 'success',
            'title' => 'Sending as ' . $sendingAs,
            'detail' => null,
        ],
        $selectedSendingDomain !== null && !$selectedSendingDomain->isVerified() => [
            'tone' => 'success',
            'title' => 'Sending as ' . $sendingAs,
            'detail' => "Drupal keeps sending from {$site->relayFromAddress()} until {$selectedSendingDomain->domain} is verified.",
        ],
        default => [
            'tone' => 'success',
            'title' => 'Sending as ' . $sendingAs,
            'detail' => 'Email works now. To send from your own address, add a sending domain below.',
        ],
    };
    // Once mail is going out the way it was set up, the setup itself is folded away.
    $emailSettled =
        $site->email_sending_enabled &&
        ($site->email_use_platform_relay ? $sendingDomains->every(fn($domain) => $domain->isVerified()) : filled($site->smtp_host)) &&
        $errors->isEmpty() &&
        $errors->sendingDomain->isEmpty();
    $previewAddress = $selectedSendingDomain ? $relayFromLocal . '@' . $selectedSendingDomain->domain : $site->relayFromAddress();
@endphp
<section id="email" aria-labelledby="email-h" class="scroll-mt-6">
    <h2 id="email-h" class="text-base font-semibold text-fg">Outgoing email</h2>
    <p class="mt-0.5 text-fg-muted">Password resets, contact forms and any other email your Drupal site sends.</p>

    <form id="email-settings" method="POST" action="{{ route('sites.email.save', $site->slug) }}" class="mt-4 space-y-4">
        @csrf
        <x-lifna::card>
            <div class="flex items-start justify-between gap-4">
                <div data-email-status class="flex min-w-0 items-start gap-2.5">
                    <x-lifna::status-dot class="mt-1.5" size="lg" :tone="$emailStatus['tone']" :label="$site->email_sending_enabled ? 'On' : 'Off'" />
                    <div class="min-w-0">
                        <p class="break-words font-medium text-fg">{{ $emailStatus['title'] }}</p>
                        @if ($emailStatus['detail'])
                            <p class="mt-0.5 break-words text-fg-muted">{{ $emailStatus['detail'] }}</p>
                        @endif
                    </div>
                </div>
                <input type="hidden" name="email_sending_enabled" value="0">
                <div class="flex flex-shrink-0 items-center gap-2.5">
                    <span class="text-fg max-sm:sr-only" aria-hidden="true">Allow this site to send email</span>
                    <x-lifna::toggle name="email_sending_enabled" value="1" label="Allow this site to send email" :checked="(bool) old('email_sending_enabled', $site->email_sending_enabled)" />
                </div>
            </div>
        </x-lifna::card>

        <details class="group/email" data-email-setup @if (!$emailSettled) open @endif>
            <summary @class([
                'cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-fg hover:underline [&::-webkit-details-marker]:hidden',
                'inline-flex' => $emailSettled,
                'hidden' => !$emailSettled,
            ])>
                <iconify-icon icon="lucide:chevron-right" class="text-fg-muted transition-transform group-open/email:rotate-90"
                    aria-hidden="true"></iconify-icon>Change how email is sent
            </summary>
            <div @class(['space-y-4', 'mt-4' => $emailSettled])>
                <x-lifna::card title="1. Choose who delivers your email">
                    <fieldset>
                        <legend class="sr-only">Who delivers your email</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-lifna::choice-card name="mode" value="platform" :checked="$emailMode === 'platform'" label="Lifna (recommended)" :description="'Works straight away. ' . number_format(config('lifna.platform_smtp.monthly_quota')) . ' emails a month included.'" />
                            <x-lifna::choice-card name="mode" value="custom" :checked="$emailMode === 'custom'" label="My own SMTP server"
                                description="For when you already pay a mail provider." />
                        </div>
                    </fieldset>
                    @if (str_contains((string) config('lifna.platform_smtp.host'), 'resend.com'))
                        <p class="mt-3 flex items-center gap-1.5 text-xs text-fg-muted" data-email-provider="resend">Lifna delivers email through
                            <x-lifna::brand-logo brand="resend" size="xs" />Resend
                        </p>
                    @endif
                </x-lifna::card>

                <div data-email-platform-details @class(['space-y-4', 'hidden' => $emailMode !== 'platform'])>
                    <x-lifna::card title="2. Sending domain" data-sending-domains
                        subtitle="Optional. Set this up to send from your own address instead of Lifna's. You need access to your domain's DNS settings.">
                        @foreach ($sendingDomains as $sendingDomain)
                            @php
                                $records = collect($sendingDomain->records());
                                $isRecordVerified = fn(array $record): bool => ($record['status'] ?? null) === 'verified';
                                $failing = $sendingDomain->failingRecords();
                                $elsewhere = $sendingDomain->registeredElsewhere();
                                $verified = $sendingDomain->isVerified();
                                $alternative = $elsewhere ? $sendingDomain->suggestedAlternative() : null;
                                $done = $verified ? $records : $records->filter($isRecordVerified);
                                $needed = $verified ? collect() : $records->reject($isRecordVerified);
                            @endphp
                            <div @class([
                                'space-y-4',
                                'mt-5 border-t border-line pt-5' => !$loop->first,
                            ]) data-sending-domain="{{ $sendingDomain->domain }}">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <label @class([
                                        'flex min-w-0 items-start gap-2.5',
                                        'cursor-pointer' => $sendingDomains->count() > 1,
                                    ])>
                                        @if ($sendingDomains->count() > 1)
                                            <input type="radio" name="sending_domain_id" value="{{ $sendingDomain->id }}" @checked($selectedSendingDomainId === $sendingDomain->id)
                                                class="mt-0.5 h-4 w-4 flex-shrink-0 border-line-control text-fg focus:ring-2 focus:ring-accent/25"
                                                aria-label="Send from {{ $sendingDomain->domain }}">
                                        @else
                                            <input type="hidden" name="sending_domain_id" value="{{ $sendingDomain->id }}">
                                        @endif
                                        <span class="min-w-0">
                                            <span class="flex flex-wrap items-center gap-2">
                                                <span class="break-all font-mono font-medium text-fg">{{ $sendingDomain->domain }}</span>
                                                <x-lifna::badge :tone="$elsewhere ? 'warning' : $sendingDomain->statusTone()"
                                                    :pulse="$sendingDomain->isVerifying()">{{ $elsewhere ? 'In use elsewhere' : $sendingDomain->statusLabel() }}</x-lifna::badge>
                                            </span>
                                            @if ($sendingDomain->last_checked_at && !$elsewhere)
                                                <span
                                                    class="mt-0.5 block text-xs text-fg-muted">{{ 'Checked ' . $sendingDomain->last_checked_at->diffForHumans() . ($verified ? '' : ' · Lifna checks again every 10 minutes') }}</span>
                                            @endif
                                        </span>
                                    </label>
                                    <x-lifna::button type="button" variant="ghost" size="sm" icon="lucide:trash-2"
                                        onclick="openConfirmModal('confirm-remove-sending-domain-{{ $sendingDomain->id }}')">Remove</x-lifna::button>
                                </div>

                                @if ($elsewhere)
                                    <x-lifna::alert tone="warning" :live="false" data-sending-domain-in-use>
                                        {{ $sendingDomain->domain }} is already set up to send email from another account, often an older hosting platform.
                                        @if ($alternative)
                                            The quickest fix is to send from <span class="break-all font-mono text-xs text-fg">{{ $alternative }}</span>
                                            instead.
                                        @else
                                            Remove it there first, or pick a different domain.
                                        @endif
                                        @if ($alternative)
                                            <div class="mt-3">
                                                <x-lifna::button size="sm"
                                                    form="sending-domain-replace-{{ $sendingDomain->id }}">{{ 'Use ' . $alternative }}</x-lifna::button>
                                            </div>
                                        @endif
                                    </x-lifna::alert>
                                @else
                                    @unless ($verified)
                                        <x-lifna::steps :steps="['Domain added', 'Add DNS records', 'Verified']" :current="1" :failed="$sendingDomain->hasFailed()" label="Setting up {{ $sendingDomain->domain }}" />
                                    @endunless
                                    @if ($sendingDomain->check_error)
                                        <x-lifna::alert tone="danger" :live="false">{{ $sendingDomain->check_error }}</x-lifna::alert>
                                    @elseif ($sendingDomain->hasFailed() && $failing !== [])
                                        <x-lifna::alert tone="danger"
                                            :live="false">{{ count($failing) . ' ' . Str::plural('record', count($failing)) . " didn't pass. Fix " . (count($failing) === 1 ? 'it' : 'them') . ' at your DNS provider, then verify again.' }}</x-lifna::alert>
                                    @endif

                                    @if ($needed->isNotEmpty())
                                        <div data-dns-needed>
                                            <h4 class="font-medium text-fg">
                                                {{ $done->isEmpty() ? 'Add ' . ($needed->count() === 1 ? 'this record' : 'these ' . $needed->count() . ' records') . ' to your DNS' : $done->count() . ' of ' . $records->count() . ' records verified, still needed:' }}
                                            </h4>
                                            <p class="mt-0.5 text-fg-muted">Sign in where {{ $sendingDomain->domain }} is managed, add each record exactly as
                                                shown,
                                                then come
                                                back and verify. DNS changes can take a few hours to show up.</p>
                                            @include('sites.partials.email-dns-records', [
                                                'records' => $needed,
                                                'caption' => 'DNS records still needed for ' . $sendingDomain->domain,
                                            ])
                                            <x-lifna::button class="mt-3" size="sm" icon="lucide:badge-check"
                                                form="sending-domain-verify-{{ $sendingDomain->id }}">Verify records</x-lifna::button>
                                        </div>
                                    @elseif (!$verified)
                                        <x-lifna::button variant="secondary" size="sm" icon="lucide:badge-check"
                                            form="sending-domain-verify-{{ $sendingDomain->id }}">Verify records</x-lifna::button>
                                    @endif

                                    @if ($done->isNotEmpty())
                                        <x-lifna::disclosure :title="$verified ? 'All ' . $records->count() . ' DNS records verified' : 'Verified records'" :level="4" :summary="$verified ? 'Keep them in your DNS' : $done->count() . ' done, nothing to do'">
                                            @include('sites.partials.email-dns-records', [
                                                'records' => $done,
                                                'framed' => false,
                                                'caption' => 'Verified DNS records for ' . $sendingDomain->domain,
                                            ])
                                        </x-lifna::disclosure>
                                    @endif
                                    @if ($records->isNotEmpty())
                                        <p class="text-xs text-fg-muted [overflow-wrap:anywhere]">Optional, helps email reach inboxes: a DMARC record,
                                            <code class="font-mono text-fg">TXT _dmarc.{{ $sendingDomain->domain }}</code> with <code
                                                class="font-mono text-fg">v=DMARC1;
                                                p=none;</code>
                                        </p>
                                    @endif
                                @endif
                            </div>
                        @endforeach

                        <details class="{{ $sendingDomains->isEmpty() ? '' : 'mt-5 border-t border-line pt-4' }}"
                            @if ($sendingDomains->isEmpty() || $errors->sendingDomain->any()) open @endif>
                            <summary @class([
                                'cursor-pointer list-none items-center gap-1.5 font-medium text-fg hover:underline [&::-webkit-details-marker]:hidden',
                                'hidden' => $sendingDomains->isEmpty(),
                                'inline-flex' => $sendingDomains->isNotEmpty(),
                            ])>
                                <iconify-icon icon="lucide:plus" aria-hidden="true"></iconify-icon> Add another domain
                            </summary>
                            @if ($sendingDomains->isEmpty())
                                <x-lifna::steps :steps="['Add your domain', 'Add DNS records', 'Verified']" :current="0" label="Setting up a sending domain" />
                            @endif
                            <div class="mt-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_14rem_auto] sm:items-end">
                                <div class="min-w-0">
                                    <x-lifna::label for="sending-domain-name">Domain</x-lifna::label>
                                    <x-lifna::input id="sending-domain-name" type="text" name="domain" form="sending-domain-add"
                                        value="{{ old('domain') }}"
                                        placeholder="{{ $sendingDomains->isEmpty() ? $suggestedSendingDomain : 'notifications.example.com' }}"
                                        autocomplete="off" spellcheck="false" class="font-mono" />
                                </div>
                                <div>
                                    <x-lifna::label for="sending-domain-region">Send from</x-lifna::label>
                                    <x-lifna::select id="sending-domain-region" name="region" form="sending-domain-add">
                                        @foreach (\App\Models\SiteSendingDomain::REGIONS as $value => $label)
                                            <option value="{{ $value }}" @selected(old('region', config('lifna.resend.region')) === $value)>{{ $label }}</option>
                                        @endforeach
                                    </x-lifna::select>
                                </div>
                                <x-lifna::button variant="secondary" icon="lucide:plus" form="sending-domain-add">Add domain</x-lifna::button>
                            </div>
                            <x-field-error :messages="$errors->sendingDomain->get('domain')" class="text-xs" />
                            <p class="mt-2 text-xs text-fg-muted">We suggest a subdomain such as <span
                                    class="break-all font-mono">{{ $suggestedSendingDomain }}</span>, so it never
                                clashes with your team's own email. Lifna shows the DNS records to add next.</p>
                        </details>
                    </x-lifna::card>

                    <x-lifna::card title="3. Sender" subtitle="Who people see the email is from.">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="min-w-0">
                                <x-lifna::label for="relay-from-name">From name</x-lifna::label>
                                <x-lifna::input id="relay-from-name" type="text" name="relay_from_name"
                                    value="{{ old('relay_from_name', $site->relay_from_name) }}" placeholder="{{ $site->name }}" data-sender-name />
                            </div>
                            <div class="min-w-0">
                                <x-lifna::label for="relay-from-local">From address</x-lifna::label>
                                @if ($selectedSendingDomain)
                                    <span
                                        class="flex rounded-control border border-line-control bg-surface focus-within:border-accent focus-within:ring-2 focus-within:ring-accent/25">
                                        <x-lifna::input id="relay-from-local" type="text" name="relay_from_local" value="{{ $relayFromLocal }}"
                                            autocomplete="off" class="!w-0 min-w-0 flex-1 !border-0 focus:!ring-0" data-sender-local />
                                        <span data-sender-suffix
                                            class="flex max-w-[65%] flex-shrink-0 items-center truncate rounded-r-control border-l border-line bg-subtle px-3 text-sm text-fg-muted">{{ '@' . $selectedSendingDomain->domain }}</span>
                                    </span>
                                    <x-field-error :messages="$errors->get('relay_from_local')" class="text-xs" />
                                @else
                                    <x-lifna::input id="relay-from-local" type="text" value="{{ $site->relayFromAddress() }}" disabled
                                        aria-describedby="relay-from-hint" />
                                    <span id="relay-from-hint"
                                        class="mt-1 block text-xs text-fg-muted">{{ 'Add a sending domain to send as your own address.' }}</span>
                                @endif
                            </div>
                        </div>
                        <p class="mt-4 rounded-control bg-subtle px-3 py-2.5 text-fg-muted [overflow-wrap:anywhere]" data-sender-preview>
                            People will see: <span class="font-medium text-fg"><span data-preview-name
                                    data-fallback="{{ $site->name }}">{{ old('relay_from_name', $site->relayFromName()) }}</span>
                                &lt;<span data-preview-address>{{ $previewAddress }}</span>&gt;</span>
                            @if ($selectedSendingDomain && !$selectedSendingDomain->isVerified())
                                <span class="block text-xs">Once {{ $selectedSendingDomain->domain }} is verified and you save. Until then,
                                    {{ $site->relayFromAddress() }}.</span>
                            @endif
                        </p>
                    </x-lifna::card>

                    <x-lifna::disclosure title="Technical details" summary="Sending key and environment variables">
                        <dl class="divide-y divide-line">
                            <div class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:justify-between sm:px-5">
                                <dt class="text-fg-muted">Sending key</dt>
                                <dd class="text-fg sm:text-right">
                                    @if ($site->resend_api_key_id)
                                        <code class="font-mono text-xs">lifna-{{ $site->slug }}</code>
                                        <span class="text-fg-muted">· can only send, and only as
                                            {{ substr(strrchr($site->relayFromAddress(), '@'), 1) }}</span>
                                    @else
                                        Created for this site when you save
                                    @endif
                                </dd>
                            </div>
                            <div class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:justify-between sm:px-5">
                                <dt class="text-fg-muted">Environment variables</dt>
                                <dd class="break-words font-mono text-xs leading-5 text-fg sm:text-right">RESEND_API_KEY · MAIL_FROM_ADDRESS · MAIL_FROM_NAME
                                </dd>
                            </div>
                        </dl>
                    </x-lifna::disclosure>
                </div>

                <div data-email-custom-details @class(['hidden' => $emailMode !== 'custom'])>
                    <x-lifna::card title="2. Custom SMTP details" subtitle="Your mail provider lists these, usually under SMTP or sending settings.">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="min-w-0">
                                <x-lifna::label for="smtp-host">Host</x-lifna::label>
                                <x-lifna::input id="smtp-host" type="text" name="smtp_host" value="{{ old('smtp_host', $site->smtp_host) }}"
                                    placeholder="smtp.example.com" class="font-mono" />
                            </div>
                            <div class="min-w-0">
                                <x-lifna::label for="smtp-port">Port</x-lifna::label>
                                <x-lifna::input id="smtp-port" type="number" name="smtp_port" value="{{ old('smtp_port', $site->smtp_port ?: 587) }}"
                                    class="font-mono" />
                            </div>
                            <div class="min-w-0">
                                <x-lifna::label for="smtp-username">Username</x-lifna::label>
                                <x-lifna::input id="smtp-username" type="text" name="smtp_username"
                                    value="{{ old('smtp_username', $site->smtp_username) }}" autocomplete="off" class="font-mono" />
                            </div>
                            <div class="min-w-0">
                                <x-lifna::label for="smtp-password">Password</x-lifna::label>
                                <x-lifna::input id="smtp-password" type="password" name="smtp_password"
                                    placeholder="{{ $site->smtp_password ? 'Leave blank to keep current password' : '' }}" autocomplete="new-password"
                                    class="font-mono" />
                            </div>
                            <div class="min-w-0">
                                <x-lifna::label for="smtp-encryption">Encryption</x-lifna::label>
                                <x-lifna::select id="smtp-encryption" name="smtp_encryption">
                                    @foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL/TLS', 'none' => 'None'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('smtp_encryption', $site->smtp_encryption ?: 'tls') === $value)>{{ $label }}</option>
                                    @endforeach
                                </x-lifna::select>
                            </div>
                            <div class="min-w-0">
                                <x-lifna::label for="smtp-from-address">From address</x-lifna::label>
                                <x-lifna::input id="smtp-from-address" type="email" name="smtp_from_address"
                                    value="{{ old('smtp_from_address', $site->smtp_from_address) }}" placeholder="noreply@example.com" />
                            </div>
                            <div class="min-w-0 sm:col-span-2">
                                <x-lifna::label for="smtp-from-name">From name</x-lifna::label>
                                <x-lifna::input id="smtp-from-name" type="text" name="smtp_from_name"
                                    value="{{ old('smtp_from_name', $site->smtp_from_name) }}" placeholder="{{ $site->name }}" />
                            </div>
                        </div>
                    </x-lifna::card>
                </div>
            </div>
        </details>

        <x-lifna::button type="submit">Save email settings</x-lifna::button>
    </form>

    <form id="sending-domain-add" method="POST" action="{{ route('sites.email.domains.store', $site->slug) }}" class="hidden">
        @csrf
    </form>
    @foreach ($sendingDomains as $sendingDomain)
        @if ($sendingDomain->registeredElsewhere() && $sendingDomain->suggestedAlternative())
            <form id="sending-domain-replace-{{ $sendingDomain->id }}" method="POST" action="{{ route('sites.email.domains.store', $site->slug) }}"
                class="hidden">
                @csrf
                <input type="hidden" name="domain" value="{{ $sendingDomain->suggestedAlternative() }}">
                <input type="hidden" name="region" value="{{ $sendingDomain->region }}">
                <input type="hidden" name="replaces" value="{{ $sendingDomain->id }}">
            </form>
        @endif
        <form id="sending-domain-verify-{{ $sendingDomain->id }}" method="POST"
            action="{{ route('sites.email.domains.verify', [$site->slug, $sendingDomain->id]) }}" class="hidden">
            @csrf
        </form>
        <x-confirm-modal id="confirm-remove-sending-domain-{{ $sendingDomain->id }}" title="Remove {{ $sendingDomain->domain }}?"
            message="It's also removed from Resend. If Drupal sends from it, it goes back to Lifna's default sender until you add another domain."
            confirmLabel="Remove domain" method="DELETE" :action="route('sites.email.domains.destroy', [$site->slug, $sendingDomain->id])" />
    @endforeach
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.addEventListener('DOMContentLoaded', () => {
            const one = selector => document.querySelector(selector);
            const syncMode = () => {
                const mode = one('input[name="mode"]:checked')?.value;
                one('[data-email-platform-details]')?.classList.toggle('hidden', mode !== 'platform');
                one('[data-email-custom-details]')?.classList.toggle('hidden', mode !== 'custom');
            };
            document.querySelectorAll('input[name="mode"]').forEach(radio => radio.addEventListener('change', syncMode));
            syncMode();

            const suffix = one('[data-sender-suffix]');
            const syncSender = () => {
                const name = one('[data-preview-name]');
                name.textContent = one('[data-sender-name]').value.trim() || name.dataset.fallback;
                const local = one('[data-sender-local]');
                if (local && suffix) one('[data-preview-address]').textContent = local.value.trim() + suffix.textContent.trim();
            };
            document.querySelectorAll('[data-sender-name], [data-sender-local]').forEach(input => input.addEventListener('input', syncSender));
            document.querySelectorAll('input[name="sending_domain_id"][type="radio"]').forEach(radio => radio.addEventListener('change', () => {
                const domain = radio.closest('[data-sending-domain]')?.dataset.sendingDomain;
                if (!suffix || !domain) return;
                suffix.textContent = '@' + domain;
                syncSender();
            }));

            document.querySelectorAll('[data-copy-value]').forEach(button => button.addEventListener('click', () => {
                navigator.clipboard?.writeText(button.dataset.copyValue).then(() => {
                    const icon = button.querySelector('iconify-icon');
                    icon?.setAttribute('icon', 'lucide:check');
                    setTimeout(() => icon?.setAttribute('icon', 'lucide:copy'), 1500);
                });
            }));
        });
    </script>
</section>
