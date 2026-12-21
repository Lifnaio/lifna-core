<x-guest-layout title="Thanks" subtitle="We have your details.">
    <div class="text-center">
        <span class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-subtle" aria-hidden="true">
            <iconify-icon icon="lucide:check" class="text-lg text-fg"></iconify-icon>
        </span>
        <p class="mt-4 text-fg-muted">Thanks, we will be in touch when Lifna is ready for early access.</p>
    </div>

    <x-slot:footer>
        <x-lifna::link :href="route('welcome')">Back to Lifna</x-lifna::link>
    </x-slot:footer>
</x-guest-layout>
