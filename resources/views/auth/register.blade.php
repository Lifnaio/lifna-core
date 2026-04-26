<x-guest-layout title="Create your Lifna account">
    <form method="POST" action="{{ route('register.post') }}" class="space-y-5">
        @csrf

        {{-- Account type --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-2">Account type</label>
            <div class="grid grid-cols-2 gap-3">
                <label class="relative">
                    <input type="radio" name="account_type" value="customer" class="sr-only peer" {{ old('account_type', 'customer') === 'customer' ? 'checked' : '' }}>
                    <div class="border-2 rounded-lg p-4 cursor-pointer peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                        <div class="text-2xl mb-1">👤</div>
                        <div class="text-sm font-semibold text-gray-900">Developer</div>
                        <div class="text-xs text-gray-500">Personal / small team</div>
                    </div>
                </label>
                <label class="relative">
                    <input type="radio" name="account_type" value="agency" class="sr-only peer" {{ old('account_type') === 'agency' ? 'checked' : '' }}>
                    <div class="border-2 rounded-lg p-4 cursor-pointer peer-checked:border-purple-600 peer-checked:bg-purple-50 border-gray-200 hover:border-gray-300 transition-colors">
                        <div class="text-2xl mb-1">🏢</div>
                        <div class="text-sm font-semibold text-gray-900">Agency</div>
                        <div class="text-xs text-gray-500">Manage client sites</div>
                    </div>
                </label>
            </div>
        </div>

        <div>
            <label for="name" class="block text-sm font-medium text-gray-700 mb-1">Full name</label>
            <input id="name" name="name" type="text" autocomplete="name" required value="{{ old('name') }}"
                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
        </div>

        <div>
            <label for="company_name" class="block text-sm font-medium text-gray-700 mb-1">Company / Agency name <span class="text-gray-400">(optional)</span></label>
            <input id="company_name" name="company_name" type="text" value="{{ old('company_name') }}"
                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
        </div>

        <div>
            <label for="email" class="block text-sm font-medium text-gray-700 mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
        </div>

        <div>
            <label for="password" class="block text-sm font-medium text-gray-700 mb-1">Password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required
                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
        </div>

        <div>
            <label for="password_confirmation" class="block text-sm font-medium text-gray-700 mb-1">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required
                   class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
        </div>

        <div class="space-y-3 pt-2">
            <label class="flex items-start gap-3">
                <input type="checkbox" name="terms_accepted" value="1" required class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                <span class="text-sm text-gray-700">I agree to the <a href="{{ route('terms') }}" target="_blank" class="text-purple-600 underline">Terms of Service</a> <span class="text-red-500">*</span></span>
            </label>
            <label class="flex items-start gap-3">
                <input type="checkbox" name="privacy_accepted" value="1" required class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                <span class="text-sm text-gray-700">I have read the <a href="{{ route('privacy') }}" target="_blank" class="text-purple-600 underline">Privacy Policy</a> <span class="text-red-500">*</span></span>
            </label>
            <label class="flex items-start gap-3">
                <input type="checkbox" name="marketing_consent" value="1" class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                <span class="text-sm text-gray-700">I'd like to receive product updates and news (optional)</span>
            </label>
        </div>

        <button type="submit"
                class="w-full flex justify-center py-2.5 px-4 border border-transparent rounded-lg shadow-sm text-sm font-semibold text-white bg-purple-600 hover:bg-purple-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-purple-500 transition-colors">
            Create account
        </button>

        <p class="text-xs text-gray-500 text-center">
            Lifna hosting is EU-based. Your data is stored in the European Union.
        </p>
    </form>

    <p class="mt-6 text-center text-sm text-gray-600">
        Already have an account?
        <a href="{{ route('login') }}" class="font-semibold text-purple-600 hover:text-purple-500">Sign in</a>
    </p>
</x-guest-layout>
