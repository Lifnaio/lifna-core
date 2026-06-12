<x-app-layout title="Users (Admin)">
    <x-page-header title="Users" subtitle="Create accounts, block access, and reset temporary passwords." icon="lucide:users" />

    @if (session('temporary_password'))
        <x-card class="mb-5" tone="warning" title="Temporary password generated"
            subtitle="Share this with the user through a trusted channel. It is only shown once.">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="text-sm font-medium text-slate-900">{{ session('temporary_password_email') }}</p>
                    <code class="mt-2 inline-flex rounded-lg bg-slate-950 px-3 py-2 text-sm font-semibold text-white">{{ session('temporary_password') }}</code>
                </div>
                <x-badge tone="warning" icon="lucide:key-round">One-time display</x-badge>
            </div>
        </x-card>
    @endif

    <x-card class="mb-5" title="Add user" subtitle="Public signup is disabled, so admins can create invited accounts here.">
        <form method="POST" action="{{ route('admin.users.store') }}" class="grid gap-4 lg:grid-cols-6">
            @csrf
            <div class="lg:col-span-2">
                <label for="name" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Name</label>
                <input id="name" name="name" type="text" value="{{ old('name') }}" required
                    class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
            </div>
            <div class="lg:col-span-2">
                <label for="email" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Email</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" required
                    class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
            </div>
            <div>
                <label for="account_type" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Type</label>
                <select id="account_type" name="account_type" required
                    class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
                    @foreach (['customer' => 'Customer', 'agency' => 'Agency', 'admin' => 'Admin'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('account_type', 'customer') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="password" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Password</label>
                <input id="password" name="password" type="text" value="{{ old('password') }}" placeholder="Auto-generate"
                    class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
                <x-password-strength for="password" />
            </div>
            <div class="lg:col-span-5">
                <label for="company_name" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Company</label>
                <input id="company_name" name="company_name" type="text" value="{{ old('company_name') }}"
                    class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
            </div>
            <div class="flex items-end">
                <x-button icon="lucide:user-plus" class="w-full">Create user</x-button>
            </div>
        </form>
    </x-card>

    <x-card padding="p-0">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">User</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Status</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Type</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Agency</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Sites</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Joined</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($users as $user)
                        <tr class="hover:bg-slate-50">
                            <td class="px-5 py-3">
                                <p class="text-sm font-medium text-slate-900">{{ $user->name }}</p>
                                <a href="mailto:{{ $user->email }}" class="text-xs text-purple-700 hover:text-purple-900">{{ $user->email }}</a>
                            </td>
                            <td class="px-5 py-3">
                                @if ($user->isBlocked())
                                    <x-badge tone="danger" icon="lucide:ban">Blocked</x-badge>
                                @elseif ($user->is(auth()->user()))
                                    <x-badge tone="purple" icon="lucide:shield">Current admin</x-badge>
                                @else
                                    <x-badge tone="success" icon="lucide:check">Active</x-badge>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                <x-badge :tone="$user->account_type === 'agency' ? 'purple' : ($user->account_type === 'admin' ? 'warning' : 'neutral')">
                                    {{ ucfirst($user->account_type) }}
                                </x-badge>
                            </td>
                            <td class="px-5 py-3 text-sm text-slate-600">{{ $user->ownedAgency->name ?? '—' }}</td>
                            <td class="px-5 py-3 font-mono text-sm text-slate-600">{{ $user->sites_count }}</td>
                            <td class="px-5 py-3 text-xs text-slate-500">{{ $user->created_at->format('d M Y') }}</td>
                            <td class="px-5 py-3">
                                <div class="flex flex-wrap justify-end gap-2">
                                    <form method="POST" action="{{ route('admin.users.reset-password', $user) }}">
                                        @csrf
                                        <x-button size="sm" variant="secondary" icon="lucide:key-round">Reset</x-button>
                                    </form>
                                    @if ($user->isBlocked())
                                        <form method="POST" action="{{ route('admin.users.unblock', $user) }}">
                                            @csrf
                                            <x-button size="sm" variant="secondary" icon="lucide:unlock">Unblock</x-button>
                                        </form>
                                    @elseif (!$user->is(auth()->user()))
                                        <form method="POST" action="{{ route('admin.users.block', $user) }}">
                                            @csrf
                                            <x-button size="sm" variant="danger" icon="lucide:ban">Block</x-button>
                                        </form>
                                    @endif
                                    @if (!$user->is(auth()->user()))
                                        <form method="POST" action="{{ route('admin.users.destroy', $user) }}"
                                            onsubmit="return confirm('Delete {{ $user->email }} and all associated sites? This will tear down hosted environments.');">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="confirm" value="DELETE USER">
                                            <x-button size="sm" variant="danger" icon="lucide:trash-2">Delete</x-button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
    <div class="mt-4">{{ $users->links() }}</div>
</x-app-layout>
