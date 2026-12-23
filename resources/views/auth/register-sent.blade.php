<x-guest-layout title="Check your email">
    <div class="text-center">
        <span class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-subtle" aria-hidden="true">
            <iconify-icon icon="lucide:mail" class="text-lg text-fg"></iconify-icon>
        </span>
        <p class="mt-4 text-fg">
            @if ($email)
                We sent a sign-up link to <span class="font-medium">{{ $email }}</span>.
            @else
                We sent a sign-up link to your email address.
            @endif
        </p>
        <p class="mt-1 text-fg-muted">Open it within an hour to choose your password. Nothing there? Check your spam folder.</p>
    </div>

    <x-slot:footer>
        Wrong address, or the link expired?
        <x-lifna::link :href="route('register')">Start again</x-lifna::link>
    </x-slot:footer>
</x-guest-layout>
