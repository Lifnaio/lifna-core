<x-guest-layout title="Choose a password" subtitle="Last step to create your Lifna account">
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
</x-guest-layout>
