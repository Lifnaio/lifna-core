<x-app-layout title="Delete User (Admin)">
    <x-page-header :title="'Delete ' . $user->email" subtitle="Confirm account deletion before any teardown starts.">
        <x-slot:actions>
            <x-button :href="route('admin.users')" variant="ghost" size="sm" icon="lucide:arrow-left">Back to users</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid gap-5 lg:grid-cols-3">
        <x-card class="lg:col-span-2" title="Deletion confirmation" tone="danger"
            subtitle="This action deletes the account, personal account record, and any hosted sites owned by this user.">
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-xs text-fg-muted">User</dt>
                    <dd class="mt-1 font-medium text-fg">{{ $user->name }}</dd>
                    <dd class="text-fg-muted">{{ $user->email }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Account type</dt>
                    <dd class="mt-1">
                        <x-badge :tone="$user->account_type === 'admin' ? 'warning' : ($user->account_type === 'agency' ? 'purple' : 'neutral')">
                            {{ ucfirst($user->account_type) }}
                        </x-badge>
                    </dd>
                </div>
            </dl>

            @if ($user->sites_count > 0)
                <x-lifna::alert tone="danger" class="mt-5">
                    <p class="font-medium">This user owns {{ $user->sites_count }} site{{ $user->sites_count === 1 ? '' : 's' }}.</p>
                    <p>Confirming deletion will also delete those sites and tear down their hosted environments.</p>
                </x-lifna::alert>
            @endif

            <form method="POST" action="{{ route('admin.users.destroy', $user) }}" class="mt-6 space-y-4">
                @csrf
                @method('DELETE')

                <div>
                    <label for="reason" class="text-sm font-medium text-fg">Reason</label>
                    <x-lifna::textarea id="reason" name="reason" rows="3" class="mt-1">{{ old('reason') }}</x-lifna::textarea>
                    @error('reason')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>

                @if ($user->sites_count > 0)
                    <x-lifna::checkbox name="delete_sites" value="1" required :checked="(bool) old('delete_sites')"
                        label="I understand this will delete all sites owned by this user and their hosted environments." />
                    @error('delete_sites')
                        <p class="text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                @endif

                <div>
                    <label for="confirm" class="text-sm font-medium text-fg">Type DELETE USER</label>
                    <x-lifna::input id="confirm" name="confirm" type="text" value="{{ old('confirm') }}" required class="mt-1" />
                    @error('confirm')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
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
                <ul class="divide-y divide-line">
                    @foreach ($user->sites as $site)
                        <li class="px-5 py-3">
                            <p class="text-sm font-semibold text-fg">{{ $site->name }}</p>
                            <p class="font-mono text-xs text-fg-muted">{{ $site->slug }}</p>
                            <p class="mt-1 text-xs text-fg-muted">{{ $site->environments_count }} environment{{ $site->environments_count === 1 ? '' : 's' }}
                            </p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>
</x-app-layout>
