<x-app-layout title="Delete User (Admin)">
    <x-page-header :title="'Delete ' . $user->email" subtitle="Confirm account deletion before any teardown starts." icon="lucide:user-x">
        <x-slot:actions>
            <x-button :href="route('admin.users')" variant="ghost" size="sm" icon="lucide:arrow-left">Back to users</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid gap-5 lg:grid-cols-3">
        <x-card class="lg:col-span-2" title="Deletion confirmation" tone="danger"
            subtitle="This action deletes the account, personal account record, and any hosted sites owned by this user.">
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wider text-slate-500">User</dt>
                    <dd class="mt-1 font-medium text-slate-900">{{ $user->name }}</dd>
                    <dd class="text-slate-500">{{ $user->email }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wider text-slate-500">Account type</dt>
                    <dd class="mt-1">
                        <x-badge :tone="$user->account_type === 'admin' ? 'warning' : ($user->account_type === 'agency' ? 'purple' : 'neutral')">
                            {{ ucfirst($user->account_type) }}
                        </x-badge>
                    </dd>
                </div>
            </dl>

            @if ($user->sites_count > 0)
                <div class="mt-5 rounded-xl border border-red-200 bg-red-50 p-4">
                    <div class="flex gap-3">
                        <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-xl text-red-700"></iconify-icon>
                        <div>
                            <p class="text-sm font-semibold text-red-950">
                                This user owns {{ $user->sites_count }} site{{ $user->sites_count === 1 ? '' : 's' }}.
                            </p>
                            <p class="mt-1 text-sm text-red-800">
                                Confirming deletion will also delete those sites and tear down their hosted environments.
                            </p>
                        </div>
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.users.destroy', $user) }}" class="mt-6 space-y-4">
                @csrf
                @method('DELETE')

                <div>
                    <label for="reason" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Reason</label>
                    <textarea id="reason" name="reason" rows="3"
                        class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-red-500 focus:ring-red-500">{{ old('reason') }}</textarea>
                    @error('reason')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                @if ($user->sites_count > 0)
                    <label class="flex gap-3 rounded-xl border border-red-200 bg-white p-4 text-sm text-slate-700">
                        <input type="checkbox" name="delete_sites" value="1" required class="mt-1 rounded border-slate-300 text-red-600 focus:ring-red-500"
                            @checked(old('delete_sites'))>
                        <span>I understand this will delete all sites owned by this user and their hosted environments.</span>
                    </label>
                    @error('delete_sites')
                        <p class="text-sm text-red-600">{{ $message }}</p>
                    @enderror
                @endif

                <div>
                    <label for="confirm" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Type DELETE USER</label>
                    <input id="confirm" name="confirm" type="text" value="{{ old('confirm') }}" required
                        class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-red-500 focus:ring-red-500">
                    @error('confirm')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap justify-end gap-2">
                    <x-button :href="route('admin.users')" variant="ghost" icon="lucide:x">Cancel</x-button>
                    <x-button variant="danger" icon="lucide:trash-2">Delete user</x-button>
                </div>
            </form>
        </x-card>

        <x-card title="Sites affected" padding="p-0">
            @if ($user->sites->isEmpty())
                <x-empty-state icon="lucide:check-circle-2" title="No sites owned by this user" />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($user->sites as $site)
                        <li class="px-5 py-3">
                            <p class="text-sm font-semibold text-slate-900">{{ $site->name }}</p>
                            <p class="font-mono text-xs text-slate-500">{{ $site->slug }}</p>
                            <p class="mt-1 text-xs text-slate-500">{{ $site->environments_count }} environment{{ $site->environments_count === 1 ? '' : 's' }}
                            </p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>
</x-app-layout>
