<x-app-layout title="Set up two-factor authentication">
    <x-page-header title="Set up two-factor authentication"
        subtitle="{{ $required ? 'Lifna needs a code from your phone as well as your password. Finish this step to continue.' : 'Add a code from your phone to your password when you sign in.' }}" />

    <div class="max-w-2xl space-y-4">
        <x-card title="Scan the QR code" subtitle="Use an authenticator app such as 1Password, Google Authenticator, Microsoft Authenticator or Authy.">
            <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                <div class="mx-auto shrink-0 rounded-card border border-line bg-surface p-3 sm:mx-0" data-two-factor-qr>
                    {!! $qrCode !!}
                </div>

                <div class="min-w-0 flex-1 space-y-4">
                    <div>
                        <p class="text-sm font-medium text-fg-muted">Can't scan it?</p>
                        <p class="mt-1 text-xs text-fg-muted">Enter this setup key in your app instead.</p>
                        <code class="mt-2 block break-all rounded-control bg-subtle px-3 py-2 font-mono text-sm text-fg"
                            data-two-factor-secret>{{ $secret }}</code>
                    </div>

                    <form method="POST" action="{{ route('account.two-factor.confirm') }}" class="space-y-3">
                        @csrf
                        <div>
                            <label for="code" class="block text-sm font-medium text-fg-muted mb-1">Enter the 6-digit code from the app</label>
                            <x-lifna::code-input autofocus required class="sm:max-w-56" :invalid="$errors->has('code')" />
                            @error('code')
                                <p class="mt-1 text-xs font-medium text-danger-fg">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="flex justify-end">
                            <x-button icon="lucide:shield-check">Turn on two-factor</x-button>
                        </div>
                    </form>
                </div>
            </div>
        </x-card>

        @if ($required)
            <form method="POST" action="{{ route('logout') }}" class="flex justify-end">
                @csrf
                <x-button variant="secondary" icon="lucide:log-out">Sign out</x-button>
            </form>
        @endif
    </div>
</x-app-layout>
