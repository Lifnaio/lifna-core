<x-guest-layout title="Set up your account" subtitle="Last step to create your Lifna account">
    <form method="POST" action="{{ $action }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email address</label>
            <input id="email" type="email" value="{{ $email }}" disabled
                class="block w-full rounded-lg border-slate-200 bg-slate-50 text-slate-500 shadow-sm text-sm">
        </div>

        <div>
            <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Your name</label>
            <input id="name" name="name" type="text" autocomplete="name" required value="{{ old('name', $name) }}"
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <fieldset data-account-for>
            <legend class="block text-sm font-medium text-slate-700 mb-2">Who is this account for?</legend>
            <div class="grid grid-cols-2 gap-2">
                <label
                    class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-200 p-3 text-sm has-[:checked]:border-purple-700 has-[:checked]:bg-purple-50">
                    <input type="radio" name="account_for" value="individual" @checked(old('account_for', 'individual') === 'individual')
                        class="mt-0.5 border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span><span class="block font-semibold text-slate-900">Just me</span><span class="text-xs text-slate-500">An individual
                            account</span></span>
                </label>
                <label
                    class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-200 p-3 text-sm has-[:checked]:border-purple-700 has-[:checked]:bg-purple-50">
                    <input type="radio" name="account_for" value="business" @checked(old('account_for') === 'business')
                        class="mt-0.5 border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span><span class="block font-semibold text-slate-900">A business</span><span class="text-xs text-slate-500">Sites shared with a
                            team</span></span>
                </label>
            </div>
            <div data-business-fields class="mt-3 {{ old('account_for') === 'business' ? '' : 'hidden' }}">
                <label for="business_name" class="block text-sm font-medium text-slate-700 mb-1">Business or team name</label>
                <input id="business_name" name="business_name" type="text" autocomplete="organization" value="{{ old('business_name') }}"
                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                <p class="mt-1 text-xs text-slate-500">We'll create a team with this name. You can invite people once you're in.</p>
            </div>
        </fieldset>

        <div>
            <label for="password" class="block text-sm font-medium text-slate-700 mb-1">Password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
            <x-password-strength for="password" />
        </div>

        <div>
            <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Create account</x-button>
    </form>

    <script>
        document.querySelectorAll('[data-account-for] input[name=account_for]').forEach((radio) => {
            radio.addEventListener('change', () => {
                document.querySelector('[data-business-fields]').classList.toggle('hidden', radio.value !== 'business');
            });
        });
    </script>
</x-guest-layout>
