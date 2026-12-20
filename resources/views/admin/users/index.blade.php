<x-app-layout title="Users (Admin)">
    @php($createFields = ['name', 'email', 'company_name', 'account_type', 'password'])
    @php($openAddUser = collect($createFields)->contains(fn($field) => $errors->has($field)))

    <x-page-header title="Users" subtitle="Create accounts, block access, and reset temporary passwords." icon="lucide:users">
        <x-slot:actions>
            <x-button type="button" icon="lucide:user-plus" data-add-user-open>Add user</x-button>
        </x-slot:actions>
    </x-page-header>

    @if (session('temporary_password'))
        <x-card class="mb-5" tone="warning" title="Temporary password generated"
            subtitle="Share this with the user through a trusted channel. It is only shown once.">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="text-sm font-medium text-fg">{{ session('temporary_password_email') }}</p>
                    <code class="mt-2 inline-flex rounded-lg bg-slate-950 px-3 py-2 text-sm font-semibold text-white">{{ session('temporary_password') }}</code>
                </div>
                <x-badge tone="warning" icon="lucide:key-round">One-time display</x-badge>
            </div>
        </x-card>
    @endif

    <x-card padding="p-0">
        <div class="flex items-center justify-between gap-3 border-b border-line px-5 py-3">
            <p class="text-sm text-fg-muted">
                <span class="font-semibold text-fg">{{ number_format($users->total()) }}</span>
                {{ Str::plural('account', $users->total()) }}
            </p>
            <p class="hidden text-xs text-fg-subtle sm:block">Public signup is disabled. New accounts are created here.</p>
        </div>
        <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
            <table class="min-w-full divide-y divide-line">
                <thead class="bg-subtle">
                    <tr>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">User</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Status</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Type</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Agency</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-fg-muted">Sites</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Joined</th>
                        <th class="px-5 py-3"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($users as $user)
                        @php($isSelf = $user->is(auth()->user()))
                        @php($agency = $user->ownedAgency ?? $user->agencies->first())
                        <tr class="hover:bg-subtle/70" data-user-row="{{ $user->email }}">
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3">
                                    <span
                                        class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-accent-soft text-sm font-semibold text-accent-fg">
                                        {{ strtoupper(substr($user->name, 0, 1)) }}
                                    </span>
                                    <div class="min-w-0">
                                        <p class="flex items-center gap-1.5 whitespace-nowrap text-sm font-medium text-fg">
                                            {{ $user->name }}
                                            @if ($isSelf)
                                                <span class="text-xs font-normal text-fg-subtle">(you)</span>
                                            @endif
                                        </p>
                                        <a href="mailto:{{ $user->email }}"
                                            class="block truncate text-xs text-fg-muted hover:text-accent-fg">{{ $user->email }}</a>
                                        @if ($user->company_name)
                                            <p class="truncate text-xs text-fg-subtle">{{ $user->company_name }}</p>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-5 py-3">
                                @if ($user->isBlocked())
                                    <x-badge tone="danger" icon="lucide:ban">Blocked</x-badge>
                                @else
                                    <x-badge tone="success" icon="lucide:check">Active</x-badge>
                                @endif
                                @unless ($user->hasTwoFactorEnabled())
                                    <x-badge tone="warning" icon="lucide:shield-alert" class="ml-1">No 2FA</x-badge>
                                @endunless
                            </td>
                            <td class="whitespace-nowrap px-5 py-3">
                                <x-badge :tone="$user->account_type === 'agency' ? 'purple' : ($user->account_type === 'admin' ? 'warning' : 'neutral')">
                                    {{ ucfirst($user->account_type) }}
                                </x-badge>
                            </td>
                            <td class="px-5 py-3 text-sm">
                                @if ($agency)
                                    <p class="whitespace-nowrap font-medium text-fg-muted">{{ $agency->name }}</p>
                                    <p class="text-xs text-fg-subtle">
                                        {{ $user->ownedAgency ? 'Owner' : ucfirst($agency->pivot->role ?? 'member') }}
                                    </p>
                                @else
                                    <span class="text-slate-300">—</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-right font-mono text-sm text-fg-muted">{{ $user->sites_count }}</td>
                            <td class="whitespace-nowrap px-5 py-3 text-xs text-fg-muted">{{ $user->created_at->format('j M Y') }}</td>
                            <td class="px-5 py-3 text-right">
                                <details data-user-actions class="inline-block text-left">
                                    <summary aria-label="Actions for {{ $user->email }}"
                                        class="inline-flex h-8 w-8 cursor-pointer list-none items-center justify-center rounded-lg text-fg-muted transition-colors hover:bg-subtle hover:text-fg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/40 [&::-webkit-details-marker]:hidden">
                                        <iconify-icon icon="lucide:ellipsis" class="text-lg"></iconify-icon>
                                    </summary>
                                    <div data-user-actions-menu
                                        class="fixed z-50 w-60 rounded-xl border border-line bg-surface p-1.5 text-sm shadow-lg shadow-slate-200/80">
                                        <form method="POST" action="{{ route('admin.users.password-reset-link', $user) }}">
                                            @csrf
                                            <button type="submit"
                                                class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left font-medium text-fg-muted hover:bg-subtle">
                                                <iconify-icon icon="lucide:mail" class="text-base text-fg-muted"></iconify-icon>
                                                Email password reset link
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.users.reset-password', $user) }}">
                                            @csrf
                                            <button type="submit"
                                                class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left font-medium text-fg-muted hover:bg-subtle">
                                                <iconify-icon icon="lucide:key-round" class="text-base text-fg-muted"></iconify-icon>
                                                Set temporary password
                                            </button>
                                        </form>
                                        @if ($user->hasTwoFactorEnabled())
                                            <form method="POST" action="{{ route('admin.users.reset-two-factor', $user) }}"
                                                onsubmit="return confirm('Remove two-factor authentication from this user? They will set it up again next time they sign in.')">
                                                @csrf
                                                <button type="submit"
                                                    class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left font-medium text-fg-muted hover:bg-subtle">
                                                    <iconify-icon icon="lucide:shield-off" class="text-base text-fg-muted"></iconify-icon>
                                                    Reset two-factor
                                                </button>
                                            </form>
                                        @endif
                                        @if (!$isSelf)
                                            <div class="my-1 border-t border-line"></div>
                                            @if ($user->isBlocked())
                                                <form method="POST" action="{{ route('admin.users.unblock', $user) }}">
                                                    @csrf
                                                    <button type="submit"
                                                        class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left font-medium text-fg-muted hover:bg-subtle">
                                                        <iconify-icon icon="lucide:lock-open" class="text-base text-fg-muted"></iconify-icon>
                                                        Unblock
                                                    </button>
                                                </form>
                                            @else
                                                <form method="POST" action="{{ route('admin.users.block', $user) }}">
                                                    @csrf
                                                    <button type="submit"
                                                        class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left font-medium text-danger-fg hover:bg-danger-soft">
                                                        <iconify-icon icon="lucide:ban" class="text-base"></iconify-icon>
                                                        Block access
                                                    </button>
                                                </form>
                                            @endif
                                            <a href="{{ route('admin.users.confirm-delete', $user) }}"
                                                class="flex w-full items-center gap-2 rounded-lg px-3 py-2 font-medium text-danger-fg hover:bg-danger-soft">
                                                <iconify-icon icon="lucide:trash-2" class="text-base"></iconify-icon>
                                                Delete user…
                                            </a>
                                        @endif
                                    </div>
                                </details>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
    <div class="mt-4">{{ $users->links() }}</div>

    <dialog id="add-user-dialog" data-add-user-dialog data-open-on-load="{{ $openAddUser ? 'true' : 'false' }}" aria-labelledby="add-user-title"
        class="m-0 ml-auto h-full max-h-none w-full max-w-md bg-transparent p-0 backdrop:bg-slate-900/40 backdrop:backdrop-blur-sm">
        <form method="POST" action="{{ route('admin.users.store') }}" class="flex h-full flex-col bg-surface shadow-2xl">
            @csrf
            <div class="flex items-start justify-between gap-4 border-b border-line px-6 py-5">
                <div>
                    <h2 id="add-user-title" class="text-base font-semibold text-fg">Add user</h2>
                    <p class="mt-0.5 text-sm text-fg-muted">Public signup is disabled, so accounts are created here.</p>
                </div>
                <button type="button" data-add-user-close aria-label="Close" class="rounded-lg p-1 text-fg-subtle hover:bg-subtle hover:text-fg-muted">
                    <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
                </button>
            </div>

            <div class="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                <div>
                    <label for="name" class="text-sm font-medium text-fg-muted">Name</label>
                    <input id="name" name="name" type="text" value="{{ old('name') }}" required autocomplete="off"
                        class="mt-1 w-full rounded-lg border-line text-sm shadow-sm focus:border-accent focus:ring-accent">
                    @error('name')
                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="email" class="text-sm font-medium text-fg-muted">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="off"
                        class="mt-1 w-full rounded-lg border-line text-sm shadow-sm focus:border-accent focus:ring-accent">
                    @error('email')
                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="company_name" class="text-sm font-medium text-fg-muted">Company <span
                            class="font-normal text-fg-subtle">(optional)</span></label>
                    <input id="company_name" name="company_name" type="text" value="{{ old('company_name') }}"
                        class="mt-1 w-full rounded-lg border-line text-sm shadow-sm focus:border-accent focus:ring-accent">
                </div>
                <div>
                    <label for="account_type" class="text-sm font-medium text-fg-muted">Account type</label>
                    <select id="account_type" name="account_type" required
                        class="mt-1 w-full rounded-lg border-line text-sm shadow-sm focus:border-accent focus:ring-accent">
                        @foreach (['customer' => 'Customer', 'agency' => 'Agency', 'admin' => 'Admin'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('account_type', 'customer') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="password" class="text-sm font-medium text-fg-muted">Password <span
                            class="font-normal text-fg-subtle">(optional)</span></label>
                    <input id="password" name="password" type="text" value="{{ old('password') }}" placeholder="Leave blank to auto-generate"
                        autocomplete="off" class="mt-1 w-full rounded-lg border-line text-sm shadow-sm focus:border-accent focus:ring-accent">
                    @error('password')
                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                    @enderror
                    <x-password-strength for="password" />
                </div>
            </div>

            <div class="flex justify-end gap-2 border-t border-line bg-subtle px-6 py-4">
                <x-button type="button" variant="ghost" data-add-user-close>Cancel</x-button>
                <x-button icon="lucide:user-plus">Create user</x-button>
            </div>
        </form>
    </dialog>

    <script>
        (() => {
            const dialog = document.querySelector('[data-add-user-dialog]');
            document.querySelectorAll('[data-add-user-open]').forEach(button => button.addEventListener('click', () => {
                dialog.showModal();
                dialog.querySelector('#name')?.focus();
            }));
            dialog.querySelectorAll('[data-add-user-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
            dialog.addEventListener('click', event => {
                if (event.target === dialog) dialog.close();
            });
            if (dialog.dataset.openOnLoad === 'true') dialog.showModal();

            // Menus are position:fixed so the table's horizontal scroll container can't clip them.
            const menus = Array.from(document.querySelectorAll('[data-user-actions]'));
            const closeAll = except => menus.forEach(menu => {
                if (menu !== except) menu.open = false;
            });
            const place = menu => {
                const panel = menu.querySelector('[data-user-actions-menu]');
                const anchor = menu.querySelector('summary').getBoundingClientRect();
                const height = panel.offsetHeight;
                const below = anchor.bottom + 6 + height <= window.innerHeight;
                panel.style.top = `${below ? anchor.bottom + 6 : Math.max(8, anchor.top - height - 6)}px`;
                panel.style.left = `${Math.max(8, anchor.right - panel.offsetWidth)}px`;
            };
            menus.forEach(menu => menu.addEventListener('toggle', () => {
                if (!menu.open) return;
                closeAll(menu);
                place(menu);
            }));
            document.addEventListener('click', event => {
                if (!menus.some(menu => menu.contains(event.target))) closeAll();
            });
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape') closeAll();
            });
            window.addEventListener('scroll', () => closeAll(), true);
            window.addEventListener('resize', () => closeAll());
        })();
    </script>
</x-app-layout>
