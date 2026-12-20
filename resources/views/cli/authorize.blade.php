<x-app-layout title="Authorize Lifna CLI">
    <x-page-header title="Authorize Lifna CLI" subtitle="Sign a computer in to the lifna command-line tool." icon="lucide:terminal" />

    <div class="max-w-xl">
        @if ($result === 'approve')
            <x-card>
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:circle-check" class="text-2xl text-success-fg"></iconify-icon>
                    <div>
                        <p class="text-sm font-semibold text-fg">The CLI is signed in.</p>
                        <p class="text-sm text-fg-muted mt-1">You can close this tab and go back to your terminal.</p>
                    </div>
                </div>
            </x-card>
        @elseif ($result === 'deny')
            <x-card>
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:circle-x" class="text-2xl text-fg-muted"></iconify-icon>
                    <p class="text-sm text-fg-muted">Sign-in request denied. Nothing was given access.</p>
                </div>
            </x-card>
        @elseif ($pending)
            <x-card title="Approve this sign-in?" subtitle="Only approve if you just ran lifna login yourself.">
                <dl class="space-y-2 text-sm mb-5">
                    <div class="flex justify-between gap-4">
                        <dt class="text-fg-muted">Code</dt>
                        <dd class="font-mono font-semibold text-fg tracking-widest">{{ $pending['user_code'] }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-fg-muted">Computer</dt>
                        <dd class="font-medium text-fg text-right">{{ $pending['client_name'] }}</dd>
                    </div>
                </dl>
                <p class="text-sm text-fg-muted mb-5">
                    The CLI will be able to see your sites and open shells and run Drush on environments you can manage, as {{ auth()->user()->email }}. You can
                    sign it out at any time from your account settings.
                </p>
                <div class="flex gap-3">
                    <form method="POST" action="{{ route('cli.authorize.decide') }}">
                        @csrf
                        <input type="hidden" name="code" value="{{ $pending['user_code'] }}">
                        <input type="hidden" name="decision" value="approve">
                        <x-button icon="lucide:check">Approve</x-button>
                    </form>
                    <form method="POST" action="{{ route('cli.authorize.decide') }}">
                        @csrf
                        <input type="hidden" name="code" value="{{ $pending['user_code'] }}">
                        <input type="hidden" name="decision" value="deny">
                        <x-button variant="secondary" icon="lucide:x">Deny</x-button>
                    </form>
                </div>
            </x-card>
        @else
            <x-card title="Enter the code from your terminal">
                @if ($code !== '' || $errors->has('code'))
                    <p class="text-sm text-danger-fg mb-3">{{ $errors->first('code') ?: 'That code has expired or was already used. Run lifna login again.' }}
                    </p>
                @endif
                <form method="GET" action="{{ route('cli.authorize') }}" class="flex gap-3">
                    <input name="code" type="text" required autocomplete="off" placeholder="XXXX-XXXX" maxlength="9"
                        class="block w-48 rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm font-mono uppercase tracking-widest">
                    <x-button variant="secondary" icon="lucide:arrow-right">Continue</x-button>
                </form>
            </x-card>
        @endif
    </div>
</x-app-layout>
