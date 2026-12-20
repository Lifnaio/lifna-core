<x-guest-layout title="Register interest" subtitle="Tell us a little about what you want to host with Lifna.">
    <form method="POST" action="{{ route('interest.store') }}" class="space-y-4">
        @csrf

        <div>
            <label for="name" class="block text-sm font-medium text-fg-muted mb-1">Name</label>
            <input id="name" name="name" type="text" autocomplete="name" required value="{{ old('name') }}"
                class="block w-full rounded-2xl border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <div>
            <label for="email" class="block text-sm font-medium text-fg-muted mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-2xl border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <div>
            <label for="company" class="block text-sm font-medium text-fg-muted mb-1">Company <span class="text-fg-subtle font-normal">optional</span></label>
            <input id="company" name="company" type="text" autocomplete="organization" value="{{ old('company') }}"
                class="block w-full rounded-2xl border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <div>
            <label for="account_type" class="block text-sm font-medium text-fg-muted mb-1">I am interested as</label>
            <select id="account_type" name="account_type" required
                class="block w-full rounded-2xl border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                <option value="">Select one</option>
                <option value="customer" @selected(old('account_type') === 'customer')>A site owner</option>
                <option value="agency" @selected(old('account_type') === 'agency')>An agency</option>
                <option value="not_sure" @selected(old('account_type') === 'not_sure')>Not sure yet</option>
            </select>
        </div>

        <div>
            <label for="message" class="block text-sm font-medium text-fg-muted mb-1">What are you hoping Lifna helps with? <span
                    class="text-fg-subtle font-normal">optional</span></label>
            <textarea id="message" name="message" rows="4"
                class="block w-full rounded-2xl border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">{{ old('message') }}</textarea>
        </div>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Register interest</x-button>
    </form>

    <p class="mt-6 text-center text-sm text-fg-muted">
        Already have an account?
        <a href="{{ route('login') }}" class="font-semibold text-accent-fg hover:text-accent-fg">Sign in</a>
    </p>
</x-guest-layout>
