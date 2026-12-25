<x-app-layout title="Accounts">
    @php
        $createFields = ['name', 'email', 'company_name', 'account_type', 'password'];
        $openAddUser = request()->boolean('add') || collect($createFields)->contains(fn($field) => $errors->has($field));
    @endphp

    <x-page-header title="Accounts" subtitle="Everyone who can sign in to Lifna.">
        <x-slot:actions>
            <x-button type="button" icon="lucide:user-plus" data-add-user-open>Add account</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.partials.tabs', ['group' => 'accounts'])

    @if (session('temporary_password'))
        <x-lifna::alert tone="warning" title="Temporary password for {{ session('temporary_password_email') }}" class="mb-5" data-temporary-password>
            Share it through a trusted channel. It is only shown once.
            <code class="mt-2 block w-fit rounded-control bg-subtle px-3 py-2 font-mono text-sm font-semibold text-fg">{{ session('temporary_password') }}</code>
        </x-lifna::alert>
    @endif

    <div class="space-y-4">
        <form method="GET" action="{{ route('admin.users') }}" role="search" class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 basis-full sm:max-w-xs sm:flex-1 sm:basis-auto">
                <x-lifna::search-input id="user-search" name="q" :value="$search" label="Name or email" />
            </div>
            <label for="user-status" class="sr-only">Status</label>
            <x-lifna::select id="user-status" name="status" class="!w-auto">
                @foreach (['' => 'All statuses', 'active' => 'Active', 'blocked' => 'Blocked', 'no-2fa' => 'No two-factor', 'discounted' => 'Free or discounted'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </x-lifna::select>
            <x-button variant="secondary" type="submit">Filter</x-button>
            <span class="text-xs text-fg-muted sm:ml-auto">{{ number_format($users->total()) }} {{ Str::plural('account', $users->total()) }}</span>
        </form>

        <x-lifna::table caption="Accounts" data-admin-users>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Account</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Type</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Agency</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Sites</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Discount</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Joined</th>
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($users as $user)
                    @php
                        $isSelf = $user->is(auth()->user());
                        $deal = $user->activeBillingDeals->first();
                        $agency = $user->ownedAgency ?? $user->agencies->first();
                        $typeLabel = match ($user->account_type) {
                            'admin' => 'Lifna admin',
                            default => ucfirst((string) $user->account_type),
                        };
                    @endphp
                    <tr class="relative" data-user-row="{{ $user->email }}">
                        <td data-primary class="px-4 py-3 max-sm:!pr-10">
                            <span class="font-medium text-fg">{{ $user->name }}@if ($isSelf)
                                    <span class="font-normal text-fg-muted"> (you)</span>
                                @endif
                            </span>
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $user->email }}</span>
                            @if ($user->company_name)
                                <span class="block text-xs text-fg-muted">{{ $user->company_name }}</span>
                            @endif
                        </td>
                        <td data-label="Status" class="px-4 py-3">
                            <span class="flex flex-wrap gap-1">
                                @if ($user->isBlocked())
                                    <x-badge tone="danger">Blocked</x-badge>
                                @else
                                    <x-badge tone="success">Active</x-badge>
                                @endif
                                @unless ($user->hasTwoFactorEnabled())
                                    <x-badge tone="warning">No 2FA</x-badge>
                                @endunless
                            </span>
                        </td>
                        <td data-label="Type" class="px-4 py-3">{{ $typeLabel }}</td>
                        <td data-label="Agency" class="px-4 py-3">
                            <div class="min-w-0">
                                @if ($agency)
                                    {{ $agency->name }}
                                    <span
                                        class="block text-xs text-fg-muted">{{ $user->ownedAgency ? 'Owner' : ucfirst($agency->pivot->role ?? 'member') }}</span>
                                @else
                                    <span class="text-fg-muted">None</span>
                                @endif
                            </div>

                        </td>
                        <td data-label="Sites" class="px-4 py-3 font-mono text-xs">{{ $user->sites_count }}</td>
                        <td data-label="Discount" class="px-4 py-3">@include('admin.billing-deals._account-deal')</td>
                        <td data-label="Joined" class="px-4 py-3 text-fg-muted">{{ $user->created_at->format('j M Y') }}</td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            <x-lifna::dropdown :id="'user-menu-' . $user->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $user->email" align="right" size="sm" variant="ghost"
                                data-user-actions>
                                <x-lifna::dropdown-item icon="lucide:mail" data-submit-form="user-reset-link-{{ $user->id }}">Email password reset
                                    link</x-lifna::dropdown-item>
                                <x-lifna::dropdown-item icon="lucide:key-round" data-submit-form="user-reset-password-{{ $user->id }}">Set temporary
                                    password</x-lifna::dropdown-item>
                                @include('admin.billing-deals._account-deal-items', ['type' => 'customer', 'target' => $user->email])
                                @if ($user->hasTwoFactorEnabled())
                                    <x-lifna::dropdown-item icon="lucide:shield-off" onclick="openConfirmModal('user-reset-2fa-{{ $user->id }}')">Reset
                                        two-factor…</x-lifna::dropdown-item>
                                @endif
                                @unless ($isSelf)
                                    <x-lifna::dropdown-separator />
                                    @if ($user->isBlocked())
                                        <x-lifna::dropdown-item icon="lucide:lock-open"
                                            data-submit-form="user-unblock-{{ $user->id }}">Unblock</x-lifna::dropdown-item>
                                    @else
                                        <x-lifna::dropdown-item icon="lucide:ban" onclick="openConfirmModal('user-block-{{ $user->id }}')">Block
                                            access…</x-lifna::dropdown-item>
                                    @endif
                                    <x-lifna::dropdown-item :href="route('admin.users.confirm-delete', $user)" icon="lucide:trash-2" :danger="true">Delete account…</x-lifna::dropdown-item>
                                @endunless
                            </x-lifna::dropdown>
                            @include('admin.billing-deals._end-modal', ['name' => $user->email])
                            <form id="user-reset-link-{{ $user->id }}" method="POST" action="{{ route('admin.users.password-reset-link', $user) }}"
                                class="hidden">@csrf</form>
                            <form id="user-reset-password-{{ $user->id }}" method="POST" action="{{ route('admin.users.reset-password', $user) }}"
                                class="hidden">@csrf</form>
                            @if ($user->hasTwoFactorEnabled())
                                <x-confirm-modal id="user-reset-2fa-{{ $user->id }}" title="Reset two-factor for {{ $user->email }}?"
                                    message="They set up an authenticator app again the next time they sign in." confirmLabel="Reset two-factor"
                                    confirmTone="warning" :action="route('admin.users.reset-two-factor', $user)" />
                            @endif
                            @unless ($isSelf)
                                @if ($user->isBlocked())
                                    <form id="user-unblock-{{ $user->id }}" method="POST" action="{{ route('admin.users.unblock', $user) }}"
                                        class="hidden">
                                        @csrf</form>
                                @else
                                    <x-confirm-modal id="user-block-{{ $user->id }}" title="Block {{ $user->email }}?"
                                        message="They can't sign in or use Lifna until you unblock them. Their sites keep running." confirmLabel="Block access"
                                        :action="route('admin.users.block', $user)" />
                                @endif
                            @endunless
                        </td>
                    </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-8 text-center text-fg-muted">No accounts match.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-lifna::table>
            <div>{{ $users->links() }}</div>
        </div>

        <dialog id="add-user-dialog" data-add-user-dialog data-open-on-load="{{ $openAddUser ? 'true' : 'false' }}" aria-labelledby="add-user-title"
            class="m-0 ml-auto h-full max-h-none w-full max-w-md bg-transparent p-0 backdrop:bg-black/40">
            <form method="POST" action="{{ route('admin.users.store') }}" class="flex h-full flex-col border-l border-line bg-surface shadow-overlay">
                @csrf
                <div class="flex items-start justify-between gap-4 border-b border-line px-6 py-5">
                    <div>
                        <h2 id="add-user-title" class="text-base font-semibold text-fg">Add account</h2>
                        <p class="mt-0.5 text-sm text-fg-muted">They get the password you set here, or one Lifna makes up and shows you once.</p>
                    </div>
                    <button type="button" data-add-user-close aria-label="Close" class="rounded-control p-1 text-fg-muted hover:bg-subtle hover:text-fg">
                        <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
                    </button>
                </div>

                <div class="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                    <div>
                        <x-lifna::label for="name">Name</x-lifna::label>
                        <x-lifna::input id="name" name="name" :value="old('name')" required autocomplete="off" :error="$errors->get('name')" />
                    </div>
                    <div>
                        <x-lifna::label for="email">Email</x-lifna::label>
                        <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autocomplete="off" :error="$errors->get('email')" />
                    </div>
                    <div>
                        <x-lifna::label for="company_name" :optional="true">Company</x-lifna::label>
                        <x-lifna::input id="company_name" name="company_name" :value="old('company_name')" :error="$errors->get('company_name')" />
                    </div>
                    <div>
                        <x-lifna::label for="account_type">Account type</x-lifna::label>
                        <x-lifna::select id="account_type" name="account_type" required :error="$errors->get('account_type')">
                            @foreach (['customer' => 'Customer', 'agency' => 'Agency', 'admin' => 'Lifna admin'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('account_type', 'customer') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <div>
                        <x-lifna::label for="password" :optional="true">Password</x-lifna::label>
                        <x-lifna::input id="password" name="password" :value="old('password')" placeholder="Leave blank to make one up" autocomplete="off"
                            :error="$errors->get('password')" />
                        <x-password-strength for="password" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 border-t border-line px-6 py-4">
                    <x-button type="button" variant="ghost" data-add-user-close>Cancel</x-button>
                    <x-button type="submit" icon="lucide:user-plus">Create account</x-button>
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
            })();
        </script>
    </x-app-layout>
