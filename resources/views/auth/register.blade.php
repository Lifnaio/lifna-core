<x-guest-layout title="Create your Lifna account" subtitle="60-day free trial · No card required">
    <form method="POST" action="{{ route('register.post') }}" class="space-y-4">
        @csrf

        <div>
            <label class="block text-sm font-medium text-slate-700 mb-2">Account type</label>
            <div class="grid grid-cols-2 gap-3">
                @foreach ([['customer', 'lucide:user', 'Developer', 'Personal / small team'], ['agency', 'lucide:building-2', 'Agency', 'Manage client sites']] as [$value, $icon, $label, $desc])
                    <label class="relative cursor-pointer">
                        <input type="radio" name="account_type" value="{{ $value }}" class="sr-only peer"
                            {{ old('account_type', 'customer') === $value ? 'checked' : '' }}>
                        <div
                            class="border-2 border-slate-200 rounded-xl p-3 peer-checked:border-purple-700 peer-checked:bg-purple-50 hover:border-slate-300 transition-colors">
                            <iconify-icon icon="{{ $icon }}" class="text-xl text-purple-700 block mb-1"></iconify-icon>
                            <div class="text-sm font-semibold text-slate-900">{{ $label }}</div>
                            <div class="text-xs text-slate-500">{{ $desc }}</div>
                        </div>
                    </label>
                @endforeach
            </div>
        </div>

        <div>
            <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Full name</label>
            <input id="name" name="name" type="text" autocomplete="name" required value="{{ old('name') }}"
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <div>
            <label for="company_name" class="block text-sm font-medium text-slate-700 mb-1">
                Company / Agency name <span class="text-slate-400 font-normal">(optional)</span>
            </label>
            <input id="company_name" name="company_name" type="text" value="{{ old('company_name') }}"
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <div>
            <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
                <label for="password" class="block text-sm font-medium text-slate-700 mb-1">Password</label>
                <input id="password" name="password" type="password" autocomplete="new-password" required
                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
            </div>
            <div>
                <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Confirm</label>
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required
                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
            </div>
        </div>

        <div class="space-y-2 pt-1">
            <label class="flex items-start gap-3 text-sm text-slate-700">
                <input type="checkbox" name="terms_accepted" value="1" required
                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                <span>I agree to the <a href="{{ route('terms') }}" target="_blank" class="text-purple-700 underline">Terms of Service</a> <span
                        class="text-red-500">*</span></span>
            </label>
            <label class="flex items-start gap-3 text-sm text-slate-700">
                <input type="checkbox" name="privacy_accepted" value="1" required
                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                <span>I have read the <a href="{{ route('privacy') }}" target="_blank" class="text-purple-700 underline">Privacy Policy</a> <span
                        class="text-red-500">*</span></span>
            </label>
            <label class="flex items-start gap-3 text-sm text-slate-700">
                <input type="checkbox" name="marketing_consent" value="1" class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                <span>I'd like to receive product updates and news (optional)</span>
            </label>
        </div>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Create account</x-button>

        <p class="text-xs text-slate-500 text-center">
            Lifna hosting is EU-based. Your data is stored in the European Union.
        </p>
    </form>

    <p class="mt-6 text-center text-sm text-slate-600">
        Already have an account?
        <a href="{{ route('login') }}" class="font-semibold text-purple-700 hover:text-purple-900">Sign in</a>
    </p>
</x-guest-layout>
