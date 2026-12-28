@php
    $tabs = [
        'profile' => 'Profile',
        'security' => 'Sign-in and security',
        'notifications' => 'Notifications',
        'connected' => 'Connected apps',
        'privacy' => 'Privacy and data',
    ];
    $row = 'flex flex-wrap items-center justify-between gap-3 p-4';
    $openDialog = match (old('_form')) {
        'password' => 'change-password',
        'two-factor' => 'two-factor-codes',
        'delete' => 'delete-account',
        default => null,
    };
@endphp
<x-app-layout title="Account">
    <x-lifna::page-header title="Account" subtitle="You, how you sign in, what is connected to your account and your data." />
    {{-- From 64em the sidebar lists these sections; the tabs stay for phones, where the sidebar is a drawer. --}}
    <x-lifna::tabs label="Account sections" :select="true" class="lg:hidden">
        @foreach ($tabs as $key => $label)
            <x-lifna::tab :href="route('account.show', $key === 'profile' ? [] : ['tab' => $key])" :active="$tab === $key">{{ $label }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    <div class="mt-6 max-w-3xl space-y-6" data-account-tab="{{ $tab }}">
        @if ($errors->any())
            <x-lifna::alert tone="danger">{{ $errors->first() }}</x-lifna::alert>
        @endif

        @if ($tab === 'profile')
            <x-lifna::card title="Profile" :level="2">
                <form method="POST" action="{{ route('account.profile.update') }}">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-lifna::label for="name">Name</x-lifna::label>
                            <x-lifna::input id="name" name="name" :value="old('name', $user->name)" required autocomplete="name" :error="$errors->get('name')" />
                        </div>
                        <div>
                            <x-lifna::label for="email">Email address</x-lifna::label>
                            <x-lifna::input id="email" name="email" type="email" :value="old('email', $user->email)" required autocomplete="email" :error="$errors->get('email')" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-lifna::label for="profile_current_password">Current password</x-lifna::label>
                            <x-lifna::input id="profile_current_password" name="current_password" type="password" autocomplete="current-password"
                                :error="$errors->get('current_password')" />
                            <p class="mt-1 text-xs text-fg-muted">Only needed to change your email address. We send a link to the new address to confirm it. If
                                you sign in with GitHub and have
                                no password, sign out and choose <em>Forgotten it?</em> on the sign-in page to set one.</p>
                        </div>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                        <p class="text-xs text-fg-muted">{{ 'Account type: ' . ucfirst($user->account_type) }}</p>
                        <x-lifna::button>Save</x-lifna::button>
                    </div>
                    @csrf
                    @method('PATCH')
                </form>
            </x-lifna::card>
        @elseif ($tab === 'security')
            <div class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                <div class="{{ $row }}">
                    <div class="flex min-w-0 items-start gap-3">
                        <iconify-icon icon="lucide:key-round" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        <div>
                            <p class="font-medium text-fg">Password</p>
                            <p class="text-sm text-fg-muted">At least 12 characters, with upper and lower case, a number and a symbol.</p>
                        </div>
                    </div>
                    <x-lifna::button variant="secondary" size="sm" type="button" data-lifna-open="change-password">Change password</x-lifna::button>
                </div>
                <div class="{{ $row }}" id="two-factor" data-two-factor-row>
                    <div class="flex min-w-0 items-start gap-3">
                        <iconify-icon icon="lucide:smartphone" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        <div>
                            <p class="font-medium text-fg">Two-factor authentication</p>
                            @if ($user->hasTwoFactorEnabled())
                                @php
                                    $recoveryCodesLeft = count($user->getTwoFactorRecoveryCodesDecrypted());
                                    $twoFactorLine =
                                        'A code from your phone as well as your password. Turned on ' .
                                        $user->two_factor_confirmed_at->diffForHumans() .
                                        ', ' .
                                        $recoveryCodesLeft .
                                        ' recovery ' .
                                        str('code')->plural($recoveryCodesLeft) .
                                        ' left.';
                                @endphp
                                <p class="text-sm text-fg-muted">{{ $twoFactorLine }}</p>
                            @else
                                <p class="text-sm text-fg-muted">A code from your phone as well as your password.</p>
                            @endif
                        </div>
                    </div>
                    <span class="flex items-center gap-3 text-sm text-fg-muted">
                        @if ($user->hasTwoFactorEnabled())
                            <span class="flex items-center gap-1.5"><x-lifna::status-dot tone="success" label="On" />On</span>
                            <x-lifna::button variant="secondary" size="sm" type="button" data-lifna-open="two-factor-codes">Recovery
                                codes</x-lifna::button>
                        @else
                            <span class="flex items-center gap-1.5"><x-lifna::status-dot tone="warning" label="Off" />Off</span>
                            <x-lifna::button size="sm" :href="route('account.two-factor.setup')">Set up two-factor</x-lifna::button>
                        @endif
                    </span>
                </div>
            </div>

            <x-lifna::dialog id="change-password" title="Change password" description="Enter your current password, then the new one twice.">
                <form id="change-password-form" method="POST" action="{{ route('account.password.update') }}" class="space-y-4">
                    <div>
                        <x-lifna::label for="current_password">Current password</x-lifna::label>
                        <x-lifna::input id="current_password" name="current_password" type="password" required autocomplete="current-password"
                            :error="old('_form') === 'password' ? $errors->get('current_password') : null" />
                    </div>
                    <div>
                        <x-lifna::label for="password">New password</x-lifna::label>
                        <x-lifna::input id="password" name="password" type="password" required autocomplete="new-password" :error="$errors->get('password')" />
                        <x-password-strength for="password" />
                    </div>
                    <div>
                        <x-lifna::label for="password_confirmation">Type it again</x-lifna::label>
                        <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" />
                    </div>
                    <input type="hidden" name="_form" value="password">
                    @csrf
                    @method('PATCH')
                </form>
                <x-slot:footer>
                    <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                    <x-lifna::button form="change-password-form">Update password</x-lifna::button>
                </x-slot:footer>
            </x-lifna::dialog>

            @if ($user->hasTwoFactorEnabled())
                @php
                    $twoFactorRequired = config('lifna.two_factor.required');
                @endphp
                <x-lifna::dialog id="two-factor-codes" title="Recovery codes and your phone"
                    description="Enter your current password to make new recovery codes or change the phone you use.">
                    <form id="two-factor-form" method="POST" action="{{ route('account.two-factor.recovery-codes.regenerate') }}" class="space-y-4">
                        <div>
                            <x-lifna::label for="two_factor_current_password">Current password</x-lifna::label>
                            <x-lifna::input id="two_factor_current_password" name="current_password" type="password" required
                                autocomplete="current-password" :error="old('_form') === 'two-factor' ? $errors->get('current_password') : null" />
                        </div>
                        <p class="text-fg-muted">New recovery codes replace the old ones straight away.</p>
                        <input type="hidden" name="_form" value="two-factor">
                        @csrf
                    </form>
                    <x-slot:footer>
                        <x-lifna::button :variant="$twoFactorRequired ? 'secondary' : 'danger'" form="two-factor-form" name="_method" value="DELETE"
                            formaction="{{ route('account.two-factor.destroy') }}">{{ $twoFactorRequired ? 'Move to a new phone' : 'Turn off' }}</x-lifna::button>
                        <x-lifna::button form="two-factor-form" formaction="{{ route('account.two-factor.recovery-codes.regenerate') }}">New recovery
                            codes</x-lifna::button>
                    </x-slot:footer>
                </x-lifna::dialog>
            @endif
        @elseif ($tab === 'notifications')
            @include('account.partials.notifications')
        @elseif ($tab === 'connected')
            @php
                $githubConfigured = config('lifna.github.client_id') && config('lifna.github.client_secret');
                $lastCli = $cliTokens->max('last_used_at');
                $cliLine = $cliTokens->isEmpty()
                    ? 'No computers are signed in. Install the CLI and run lifna login.'
                    : $cliTokens->count() .
                        ' ' .
                        str('computer')->plural($cliTokens->count()) .
                        ' signed in with lifna login. Last used ' .
                        ($lastCli ? \Illuminate\Support\Carbon::parse($lastCli)->diffForHumans() : 'never') .
                        '.';
                $aiLine = $mcpGrants->isEmpty()
                    ? 'No AI assistants are connected. Add ' . route('api.mcp') . ' as a custom connector or MCP server in your AI app.'
                    : $mcpGrants->count() . ' ' . str('assistant')->plural($mcpGrants->count()) . ' connected over MCP.';
            @endphp
            <div class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface" id="integrations">
                <div class="{{ $row }}" data-connected-github>
                    <div class="flex min-w-0 items-start gap-3">
                        <x-lifna::brand-logo brand="github" size="md" class="mt-0.5" />
                        <div class="min-w-0">
                            <p class="font-medium text-fg">GitHub</p>
                            @if ($user->hasGithubConnection())
                                <p class="text-sm text-fg-muted">
                                    {{ 'Connected as @' . $user->github_username . ' ' . ($user->github_connected_at?->diffForHumans() ?? '') . '. Used to import private repositories without pasting access tokens.' }}
                                </p>
                            @elseif ($githubConfigured)
                                <p class="text-sm text-fg-muted">Import private repositories without pasting access tokens into each site.</p>
                            @else
                                <p class="text-sm text-fg-muted">GitHub OAuth credentials have not been configured for this Lifna environment.</p>
                            @endif
                        </div>
                    </div>
                    @if ($user->hasGithubConnection())
                        <form method="POST" action="{{ route('github.disconnect') }}">
                            <x-lifna::button variant="secondary" size="sm">Disconnect</x-lifna::button>
                            @csrf
                            @method('DELETE')
                        </form>
                    @elseif ($githubConfigured)
                        <x-lifna::button variant="secondary" size="sm" :href="route('github.connect')">Connect GitHub</x-lifna::button>
                    @endif
                </div>
                <div class="{{ $row }}" data-connected-cli>
                    <div class="flex min-w-0 items-start gap-3">
                        <iconify-icon icon="lucide:terminal" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        <div class="min-w-0">
                            <p class="font-medium text-fg">Command line</p>
                            <p class="text-sm text-fg-muted">{{ $cliLine }}</p>
                        </div>
                    </div>
                    @if ($cliTokens->isNotEmpty())
                        <x-lifna::button variant="secondary" size="sm" type="button" data-lifna-open="cli-tokens">Manage</x-lifna::button>
                    @endif
                </div>
                <div class="{{ $row }}" data-connected-ai>
                    <div class="flex min-w-0 items-start gap-3">
                        <iconify-icon icon="lucide:bot" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        <div class="min-w-0">
                            <p class="font-medium text-fg">AI assistants</p>
                            <p class="break-words text-sm text-fg-muted">{{ $aiLine }}</p>
                        </div>
                    </div>
                    @if ($mcpGrants->isNotEmpty())
                        <x-lifna::button variant="secondary" size="sm" type="button" data-lifna-open="ai-assistants">Manage</x-lifna::button>
                    @endif
                </div>
            </div>

            @if ($cliTokens->isNotEmpty())
                <x-lifna::dialog id="cli-tokens" title="Command line" description="Computers signed in to the Lifna CLI with lifna login.">
                    <ul class="-my-2 divide-y divide-line">
                        @foreach ($cliTokens as $cliToken)
                            @php
                                $cliMeta =
                                    'Last used ' .
                                    ($cliToken->last_used_at?->diffForHumans() ?? 'never') .
                                    ($cliToken->expires_at ? ' · expires ' . $cliToken->expires_at->toFormattedDateString() : '');
                            @endphp
                            <li class="flex items-center justify-between gap-4 py-2.5">
                                <div class="min-w-0">
                                    <p class="truncate font-medium text-fg">{{ $cliToken->name }}</p>
                                    <p class="text-xs text-fg-muted">{{ $cliMeta }}</p>
                                </div>
                                <form method="POST" action="{{ route('account.cli-tokens.destroy', $cliToken) }}">
                                    <x-lifna::button variant="secondary" size="sm">Sign out<span class="sr-only">
                                            {{ $cliToken->name }}</span></x-lifna::button>
                                    @csrf
                                    @method('DELETE')
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::dialog>
            @endif

            @if ($mcpGrants->isNotEmpty())
                <x-lifna::dialog id="ai-assistants" title="AI assistants" description="AI apps connected to Lifna over MCP, such as Claude." size="lg">
                    <ul class="-my-2 divide-y divide-line">
                        @foreach ($mcpGrants as $mcpGrant)
                            @php
                                $grantScope = $mcpGrant->team
                                    ? 'every site in ' . $mcpGrant->team->name
                                    : (is_array($mcpGrant->site_ids)
                                        ? count($mcpGrant->site_ids) . ' ' . str('site')->plural(count($mcpGrant->site_ids))
                                        : 'all sites');
                                $grantMeta =
                                    'Can ' .
                                    $mcpGrant->scopeLabel() .
                                    ' · ' .
                                    $grantScope .
                                    ' · production ' .
                                    ($mcpGrant->allow_production ? 'changes allowed' : 'read-only') .
                                    ' · last used ' .
                                    ($mcpGrant->last_used_at?->diffForHumans() ?? 'never') .
                                    ($mcpGrant->expires_at ? ' · ends ' . $mcpGrant->expires_at->toFormattedDateString() : '');
                            @endphp
                            <li class="flex items-center justify-between gap-4 py-2.5">
                                <div class="min-w-0">
                                    <p class="truncate font-medium text-fg">{{ $mcpGrant->client?->name ?? 'AI assistant' }}</p>
                                    <p class="text-xs text-fg-muted">{{ $grantMeta }}</p>
                                </div>
                                <div class="flex shrink-0 items-center gap-2">
                                    <x-lifna::button variant="ghost" size="sm" :href="route('account.mcp-grants.show', $mcpGrant)">Activity</x-lifna::button>
                                    <form method="POST" action="{{ route('account.mcp-grants.destroy', $mcpGrant) }}">
                                        <x-lifna::button variant="secondary" size="sm">Disconnect</x-lifna::button>
                                        @csrf
                                        @method('DELETE')
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::dialog>
            @endif
        @else
            @php
                $retention = config('lifna.deletion_retention_days');
                $accepted = $user->terms_accepted_at
                    ? 'Terms accepted ' . $user->terms_accepted_at->format('j M Y') . ($user->terms_version ? ' (version ' . $user->terms_version . ')' : '')
                    : 'Terms not recorded';
                $privacyAccepted = $user->privacy_accepted_at ? ', privacy policy accepted ' . $user->privacy_accepted_at->format('j M Y') : '';
            @endphp
            <div class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                <div class="{{ $row }}" data-privacy-terms>
                    <div>
                        <p class="font-medium text-fg">Terms and privacy</p>
                        <p class="text-sm text-fg-muted">{{ $accepted . $privacyAccepted . '.' }}</p>
                        @if ($user->company_name)
                            <p class="text-sm text-fg-muted">{{ 'Company: ' . $user->company_name }}</p>
                        @endif
                    </div>
                    <x-lifna::link :href="route('privacy')" :external="true">Privacy policy</x-lifna::link>
                </div>
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium text-fg">A copy of your data</p>
                        <p class="text-sm text-fg-muted">Under GDPR and UK GDPR you can access, export and erase your personal data. Ask support for a copy.
                        </p>
                    </div>
                    <x-lifna::button variant="secondary" size="sm" :href="route('support.create', ['type' => 'general'])">Request a copy</x-lifna::button>
                </div>
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium text-fg">Delete your account</p>
                        <p class="text-sm text-fg-muted">{{ 'Your account and its sites are removed after a ' . $retention . '-day retention period.' }}</p>
                    </div>
                    <x-lifna::button variant="danger" size="sm" type="button"
                        data-lifna-open="delete-account">{{ __('Delete account…') }}</x-lifna::button>
                </div>
            </div>

            <x-lifna::dialog id="delete-account" title="Delete your account?"
                description="{{ 'We schedule the removal of your account and every site in it after a ' . $retention . '-day retention period. After that it cannot be undone.' }}">
                <form id="delete-account-form" method="POST" action="{{ route('account.delete') }}" class="space-y-4">
                    <div>
                        <x-lifna::label for="confirm">Type DELETE MY ACCOUNT to confirm</x-lifna::label>
                        <x-lifna::input id="confirm" name="confirm" required autocomplete="off" :error="$errors->get('confirm')" />
                    </div>
                    <div>
                        <x-lifna::label for="reason" :optional="true">Reason</x-lifna::label>
                        <x-lifna::textarea id="reason" name="reason" rows="3">{{ old('reason') }}</x-lifna::textarea>
                    </div>
                    <input type="hidden" name="_form" value="delete">
                    @csrf
                </form>
                <x-slot:footer>
                    <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                    <x-lifna::button variant="danger" form="delete-account-form">Request account deletion</x-lifna::button>
                </x-slot:footer>
            </x-lifna::dialog>
        @endif
    </div>

    <script>
        (() => {
            // Links from before the tabs pointed at sections on one long page.
            const tabs = {
                '#two-factor': 'security',
                '#integrations': 'connected'
            };
            if (tabs[location.hash] && !location.search.includes('tab=')) {
                location.replace(location.pathname + '?tab=' + tabs[location.hash]);
            }
            @if ($openDialog)
                document.addEventListener('DOMContentLoaded', () => document.getElementById(@js($openDialog))?.showModal());
            @endif
        })();
    </script>
</x-app-layout>
