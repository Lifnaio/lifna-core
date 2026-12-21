<x-guest-layout title="Choose a password" subtitle="Last step. Then you can create your first site.">
    <form method="POST" action="{{ $action }}" class="space-y-4">
        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" type="email" :value="$email" disabled />
        </div>

        <div>
            <x-lifna::label for="name">Your name</x-lifna::label>
            <x-lifna::input id="name" name="name" autocomplete="name" required :value="old('name', $name)" :invalid="$errors->has('name')" />
        </div>

        <fieldset data-account-for>
            <legend class="mb-1.5 text-sm font-medium text-fg">Who is this account for?</legend>
            <div class="grid grid-cols-2 gap-2">
                <label class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line p-3 has-[:checked]:border-fg">
                    <input type="radio" name="account_for" value="individual" @checked(old('account_for', 'individual') === 'individual')
                        class="mt-0.5 h-4 w-4 flex-shrink-0 border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                    <span><span class="block font-medium text-fg">Just me</span><span class="text-xs text-fg-muted">An individual account</span></span>
                </label>
                <label class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line p-3 has-[:checked]:border-fg">
                    <input type="radio" name="account_for" value="business" @checked(old('account_for') === 'business')
                        class="mt-0.5 h-4 w-4 flex-shrink-0 border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                    <span><span class="block font-medium text-fg">A business</span><span class="text-xs text-fg-muted">Sites shared with a team</span></span>
                </label>
            </div>
            <div data-business-fields class="mt-3 {{ old('account_for') === 'business' ? '' : 'hidden' }}">
                <x-lifna::label for="business_name">Business or team name</x-lifna::label>
                <x-lifna::input id="business_name" name="business_name" autocomplete="organization" :value="old('business_name')"
                    hint="We create a team with this name. You can invite people once you are in." />
            </div>
        </fieldset>

        <div>
            <x-lifna::label for="password">Password</x-lifna::label>
            <x-lifna::input id="password" name="password" type="password" autocomplete="new-password" required :invalid="$errors->has('password')" />
            <x-password-strength for="password" />
        </div>

        <div>
            <x-lifna::label for="password_confirmation">Type it again</x-lifna::label>
            <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required />
        </div>

        <x-lifna::button class="w-full">Create account</x-lifna::button>
        @csrf
    </form>

    <script>
        document.querySelectorAll('[data-account-for] input[name=account_for]').forEach((radio) => {
            radio.addEventListener('change', () => {
                document.querySelector('[data-business-fields]').classList.toggle('hidden', radio.value !== 'business');
            });
        });
    </script>
</x-guest-layout>
