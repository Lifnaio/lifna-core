<x-guest-layout title="Create your Lifna account" subtitle="Use GitHub to start importing Drupal projects.">
    <div class="space-y-5">
        @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
            <x-button :href="route('github.connect', ['return_to' => 'dashboard'])" variant="primary" icon="lucide:github" class="w-full justify-center">
                Continue with GitHub
            </x-button>

            <p class="text-xs leading-5 text-slate-500 text-center">
                By continuing you agree to the
                <a href="{{ route('terms') }}" target="_blank" class="font-semibold text-purple-700 hover:text-purple-900">Terms of Service</a>
                and confirm you have read the
                <a href="{{ route('privacy') }}" target="_blank" class="font-semibold text-purple-700 hover:text-purple-900">Privacy Policy</a>.
            </p>
        @else
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                GitHub registration is not configured yet.
            </div>
        @endif

        <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
            <div class="flex items-start gap-3">
                <iconify-icon icon="lucide:lock-keyhole" class="mt-0.5 text-lg text-purple-700"></iconify-icon>
                <div>
                    <p class="text-sm font-semibold text-slate-900">One secure connection</p>
                    <p class="mt-1 text-sm text-slate-600">
                        Lifna uses GitHub to verify your account and connect repositories for imports.
                    </p>
                </div>
            </div>
        </div>
    </div>

    <p class="mt-6 text-center text-sm text-slate-600">
        Already have an account?
        <a href="{{ route('login') }}" class="font-semibold text-purple-700 hover:text-purple-900">Sign in</a>
    </p>
</x-guest-layout>
