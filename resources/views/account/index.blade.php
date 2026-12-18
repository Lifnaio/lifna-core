<x-app-layout title="Account">
    <x-page-header title="Account settings" subtitle="Profile, integrations, data rights, and account closure." icon="lucide:user-cog" />

    <div class="max-w-2xl space-y-5">
        <x-card title="Account details" subtitle="Update the details you use to sign in to Lifna.">
            <form method="POST" action="{{ route('account.profile.update') }}" class="space-y-4">
                @csrf
                @method('PATCH')

                <div>
                    <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Name</label>
                    <input id="name" name="name" type="text" value="{{ old('name', $user->name) }}" required autocomplete="name"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div>
                    <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email address</label>
                    <input id="email" name="email" type="email" value="{{ old('email', $user->email) }}" required autocomplete="email"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div class="flex items-center justify-between gap-4 pt-1">
                    <p class="text-xs text-slate-500">Account type: <span class="font-medium text-slate-700">{{ ucfirst($user->account_type) }}</span></p>
                    <x-button icon="lucide:save">Save details</x-button>
                </div>
            </form>
        </x-card>

        <x-card title="Password" subtitle="Change your password using your current password.">
            <form method="POST" action="{{ route('account.password.update') }}" class="space-y-4">
                @csrf
                @method('PATCH')

                <div>
                    <label for="current_password" class="block text-sm font-medium text-slate-700 mb-1">Current password</label>
                    <input id="current_password" name="current_password" type="password" required autocomplete="current-password"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="password" class="block text-sm font-medium text-slate-700 mb-1">New password</label>
                        <input id="password" name="password" type="password" required autocomplete="new-password"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        <x-password-strength for="password" />
                    </div>
                    <div>
                        <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Confirm password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    </div>
                </div>

                <div class="flex justify-end">
                    <x-button icon="lucide:key-round">Update password</x-button>
                </div>
            </form>
        </x-card>

        <x-card id="two-factor" class="scroll-mt-6" title="Two-factor authentication"
            subtitle="A code from your phone is needed as well as your password when you sign in.">
            @if ($user->hasTwoFactorEnabled())
                <div class="space-y-4">
                    <div class="flex flex-wrap items-center gap-3">
                        <x-badge tone="success" icon="lucide:shield-check">On</x-badge>
                        @php($recoveryCodesLeft = count($user->getTwoFactorRecoveryCodesDecrypted()))
                        <p class="text-xs text-slate-500">
                            Turned on {{ $user->two_factor_confirmed_at->diffForHumans() }} ·
                            {{ $recoveryCodesLeft . ' recovery ' . Str::plural('code', $recoveryCodesLeft) }} left
                        </p>
                    </div>

                    <form method="POST" action="{{ route('account.two-factor.recovery-codes.regenerate') }}" class="space-y-3">
                        @csrf
                        <div>
                            <label for="two_factor_current_password" class="block text-sm font-medium text-slate-700 mb-1">Current password</label>
                            <input id="two_factor_current_password" name="current_password" type="password" required autocomplete="current-password"
                                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        </div>
                        <div class="flex flex-wrap justify-end gap-2">
                            <x-button variant="secondary" icon="lucide:refresh-cw" formaction="{{ route('account.two-factor.recovery-codes.regenerate') }}">
                                New recovery codes
                            </x-button>
                            @if (config('lifna.two_factor.required'))
                                <x-button variant="secondary" icon="lucide:smartphone" name="_method" value="DELETE"
                                    formaction="{{ route('account.two-factor.destroy') }}">
                                    Move to a new phone
                                </x-button>
                            @else
                                <x-button variant="danger" icon="lucide:shield-off" name="_method" value="DELETE"
                                    formaction="{{ route('account.two-factor.destroy') }}">
                                    Turn off
                                </x-button>
                            @endif
                        </div>
                    </form>
                </div>
            @else
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <x-badge tone="warning" icon="lucide:shield-alert">Off</x-badge>
                    <x-button :href="route('account.two-factor.setup')" icon="lucide:shield-check">Set up two-factor</x-button>
                </div>
            @endif
        </x-card>

        <x-card id="integrations" class="scroll-mt-6" title="GitHub" subtitle="Import private repositories without pasting access tokens into each site.">
            @if ($user->hasGithubConnection())
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-lg bg-slate-950 flex items-center justify-center flex-shrink-0">
                            <iconify-icon icon="lucide:github" class="text-white text-xl"></iconify-icon>
                        </div>
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-slate-900 truncate">{{ '@' . $user->github_username }}</p>
                            <p class="text-xs text-slate-500">Connected {{ $user->github_connected_at?->diffForHumans() }}</p>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('github.disconnect') }}">
                        @csrf
                        @method('DELETE')
                        <x-button variant="secondary" icon="lucide:unlink">Disconnect</x-button>
                    </form>
                </div>
            @elseif (config('lifna.github.client_id') && config('lifna.github.client_secret'))
                <x-button :href="route('github.connect')" variant="secondary" icon="lucide:github">Connect GitHub</x-button>
            @else
                <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <iconify-icon icon="lucide:triangle-alert" class="text-lg mt-0.5"></iconify-icon>
                    <p>GitHub OAuth credentials have not been configured for this Lifna environment.</p>
                </div>
            @endif
        </x-card>

        <x-card title="Command-line access" subtitle="Computers signed in to the Lifna CLI with lifna login.">
            @if ($cliTokens->isEmpty())
                <p class="text-sm text-slate-500">No computers are signed in. Install the CLI and run <code
                        class="font-mono text-xs bg-slate-100 rounded px-1.5 py-0.5">lifna login</code>.</p>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($cliTokens as $cliToken)
                        <li class="flex items-center justify-between gap-4 py-2.5 first:pt-0 last:pb-0">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-slate-900 truncate">{{ $cliToken->name }}</p>
                                <p class="text-xs text-slate-500">
                                    Last used {{ $cliToken->last_used_at?->diffForHumans() ?? 'never' }}
                                    @if ($cliToken->expires_at)
                                        · expires {{ $cliToken->expires_at->toFormattedDateString() }}
                                    @endif
                                </p>
                            </div>
                            <form method="POST" action="{{ route('account.cli-tokens.destroy', $cliToken) }}">
                                @csrf
                                @method('DELETE')
                                <x-button variant="secondary" size="sm" icon="lucide:log-out">Sign out</x-button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="AI assistants" subtitle="AI apps connected to Lifna over MCP, such as Claude.">
            @if ($mcpGrants->isEmpty())
                <p class="text-sm text-slate-500">No AI assistants are connected. Add <code
                        class="font-mono text-xs bg-slate-100 rounded px-1.5 py-0.5">{{ route('api.mcp') }}</code> as a custom connector or MCP server in your
                    AI app.</p>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($mcpGrants as $mcpGrant)
                        <li class="flex items-center justify-between gap-4 py-2.5 first:pt-0 last:pb-0">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-slate-900 truncate">{{ $mcpGrant->client?->name ?? 'AI assistant' }}</p>
                                <p class="text-xs text-slate-500">
                                    Can {{ $mcpGrant->scopeLabel() }}
                                    ·
                                    {{ $mcpGrant->team ? 'every site in ' . $mcpGrant->team->name : (is_array($mcpGrant->site_ids) ? count($mcpGrant->site_ids) . ' ' . Str::plural('site', count($mcpGrant->site_ids)) : 'all sites') }}
                                    · production {{ $mcpGrant->allow_production ? 'changes allowed' : 'read-only' }}
                                    · last used {{ $mcpGrant->last_used_at?->diffForHumans() ?? 'never' }}
                                </p>
                            </div>
                            <form method="POST" action="{{ route('account.mcp-grants.destroy', $mcpGrant) }}">
                                @csrf
                                @method('DELETE')
                                <x-button variant="secondary" size="sm" icon="lucide:unplug">Disconnect</x-button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="Compliance details">
            <dl class="space-y-2.5 text-sm">
                @if ($user->company_name)
                    <div class="flex justify-between gap-4">
                        <dt class="text-slate-500">Company</dt>
                        <dd class="font-medium text-slate-900 text-right">{{ $user->company_name }}</dd>
                    </div>
                @endif
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">Terms accepted</dt>
                    <dd class="font-medium text-slate-900 text-right">{{ $user->terms_accepted_at?->format('d M Y H:i') ?? '—' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">Privacy accepted</dt>
                    <dd class="font-medium text-slate-900 text-right">{{ $user->privacy_accepted_at?->format('d M Y H:i') ?? '—' }}</dd>
                </div>
            </dl>
        </x-card>

        <x-card title="Your data rights">
            <p class="text-sm text-slate-600 mb-3">
                Under GDPR and UK GDPR, you have the right to access, export, and erase your personal data. Your data is hosted in the EU.
            </p>
            <div class="space-y-1">
                <a href="{{ route('support.create', ['type' => 'general']) }}" class="flex items-center gap-2 text-sm text-purple-700 hover:text-purple-900">
                    <iconify-icon icon="lucide:download"></iconify-icon> Request a copy of your data (Subject Access Request)
                </a>
                <a href="{{ route('privacy') }}" target="_blank" class="flex items-center gap-2 text-sm text-purple-700 hover:text-purple-900">
                    <iconify-icon icon="lucide:shield"></iconify-icon> View our Privacy Policy
                </a>
            </div>
        </x-card>

        <x-card title="Delete account" tone="danger">
            <p class="text-sm text-slate-600 mb-4">
                Requesting account deletion will schedule the removal of your account and all associated sites after a
                {{ config('lifna.deletion_retention_days') }}-day retention period. This action is irreversible after the retention period.
            </p>
            <form method="POST" action="{{ route('account.delete') }}" class="space-y-3"
                onsubmit="return confirm('Are you sure? This will schedule permanent deletion of your account and all site data.')">
                @csrf
                <div>
                    <label for="confirm" class="block text-sm font-medium text-slate-700 mb-1">Type <strong>DELETE MY ACCOUNT</strong> to confirm</label>
                    <input id="confirm" name="confirm" type="text" required
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-red-500 focus:ring-red-500 text-sm">
                </div>
                <div>
                    <label for="reason" class="block text-sm font-medium text-slate-700 mb-1">Reason (optional)</label>
                    <textarea id="reason" name="reason" rows="3"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-red-500 focus:ring-red-500 text-sm"></textarea>
                </div>
                <x-button variant="danger" icon="lucide:trash-2">Request account deletion</x-button>
            </form>
        </x-card>
    </div>
</x-app-layout>
