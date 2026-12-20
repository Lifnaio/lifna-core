<x-guest-layout title="Check your email" subtitle="Your sign-up link is on its way">
    <div class="space-y-4 text-center text-sm leading-6 text-fg-muted">
        <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-accent-soft text-accent-fg">
            <iconify-icon icon="lucide:mail-check" class="text-2xl"></iconify-icon>
        </div>
        <p>
            We've sent a link to
            @if ($email)
                <span class="font-semibold text-fg">{{ $email }}</span>.
            @else
                your email address.
            @endif
            Open it within an hour to choose a password and finish creating your account.
        </p>
        <p class="text-xs text-fg-muted">Nothing there? Check your spam folder, or <a href="{{ route('register') }}"
                class="font-semibold text-accent-fg hover:text-accent-fg">try again</a>.</p>
    </div>
</x-guest-layout>
