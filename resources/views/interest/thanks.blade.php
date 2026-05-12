<x-guest-layout title="Thanks" subtitle="We have your details.">
    <div class="text-center">
        <div class="mx-auto mb-5 flex h-12 w-12 items-center justify-center rounded-2xl bg-purple-100 text-purple-700">
            <iconify-icon icon="lucide:sparkles" class="text-2xl"></iconify-icon>
        </div>
        <p class="text-sm leading-6 text-slate-700">
            Thanks — we’ll be in touch when Lifna is ready for early access.
        </p>
        <div class="mt-6 flex justify-center">
            <x-button :href="route('welcome')" variant="secondary" icon="lucide:arrow-left">Back to Lifna</x-button>
        </div>
    </div>
</x-guest-layout>
