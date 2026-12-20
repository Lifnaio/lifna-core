@php
    $canManage = $role->canManageMembers();
    $isOwner = $role === \App\Enums\TeamRole::Owner;
    $assignable = collect($roles)->filter(fn($r) => $isOwner || $r !== \App\Enums\TeamRole::Owner);
    $roleTone = fn($r) => match ($r) {
        \App\Enums\TeamRole::Owner => 'purple',
        \App\Enums\TeamRole::Admin => 'info',
        \App\Enums\TeamRole::Developer => 'success',
        default => 'neutral',
    };
@endphp
<x-app-layout :title="$team->name">
    <x-page-header :title="$team->name" icon="lucide:users"
        subtitle="{{ $members->count() }} {{ \Illuminate\Support\Str::plural('member', $members->count()) }} · {{ $siteCount }} {{ \Illuminate\Support\Str::plural('site', $siteCount) }} · You're {{ $role->label() }}" />

    <div class="max-w-3xl space-y-5">
        @if ($errors->has('role') || $errors->has('member'))
            <x-alert tone="danger">{{ $errors->first('role') ?: $errors->first('member') }}</x-alert>
        @endif

        <x-card title="Members" subtitle="Everyone here can see the team's sites. What else they can do depends on their role." padding="p-0">
            <ul class="divide-y divide-line" data-team-members>
                @foreach ($members as $member)
                    @php($memberRole = $member->membership->role)
                    @php($editable = $canManage && !$member->is(auth()->user()) && ($isOwner || $memberRole !== \App\Enums\TeamRole::Owner))
                    <li class="flex flex-col gap-3 px-6 py-4 sm:flex-row sm:items-center">
                        <div class="flex min-w-0 flex-1 items-center gap-3">
                            <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-xl bg-accent-soft ring-1 ring-accent-line">
                                <span class="text-sm font-semibold text-accent-fg">{{ strtoupper(substr($member->name, 0, 1)) }}</span>
                            </div>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-fg">
                                    {{ $member->name }}
                                    @if ($member->is(auth()->user()))
                                        <span class="font-normal text-fg-muted">(you)</span>
                                    @endif
                                </p>
                                <p class="truncate text-xs text-fg-muted">{{ $member->email }}</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($editable)
                                <form method="POST" action="{{ route('teams.members.update', [$team, $member]) }}">
                                    @csrf
                                    @method('PATCH')
                                    <label class="sr-only" for="role-{{ $member->id }}">Role for {{ $member->name }}</label>
                                    <select id="role-{{ $member->id }}" name="role" onchange="this.form.requestSubmit()"
                                        class="rounded-lg border-line-control py-1.5 text-sm shadow-sm focus:border-accent focus:ring-accent">
                                        @foreach ($assignable as $option)
                                            <option value="{{ $option->value }}" @selected($option === $memberRole)>{{ $option->label() }}</option>
                                        @endforeach
                                    </select>
                                </form>
                                <form method="POST" action="{{ route('teams.members.destroy', [$team, $member]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" title="Remove {{ $member->name }}" aria-label="Remove {{ $member->name }}"
                                        class="flex h-8 w-8 items-center justify-center rounded-lg text-fg-subtle hover:bg-danger-soft hover:text-danger-fg">
                                        <iconify-icon icon="lucide:user-minus"></iconify-icon>
                                    </button>
                                </form>
                            @else
                                <x-badge :tone="$roleTone($memberRole)">{{ $memberRole->label() }}</x-badge>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-card>

        @if ($canManage)
            <x-card title="Invite people" subtitle="They'll get an email with a link that works for 7 days.">
                <form method="POST" action="{{ route('teams.invitations.store', $team) }}"
                    class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_10rem_auto] sm:items-end">
                    @csrf
                    <div>
                        <label for="invite-email" class="block text-xs font-medium text-fg-muted mb-1">Email address</label>
                        <input id="invite-email" name="email" type="email" value="{{ old('email') }}" required placeholder="name@example.com"
                            class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                    </div>
                    <div>
                        <label for="invite-role" class="block text-xs font-medium text-fg-muted mb-1">Role</label>
                        <select id="invite-role" name="role"
                            class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                            @foreach ($assignable as $option)
                                <option value="{{ $option->value }}" @selected(old('role', 'developer') === $option->value)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-button icon="lucide:send">Send invite</x-button>
                </form>
                @error('email')
                    <p class="mt-2 text-xs text-danger-fg">{{ $message }}</p>
                @enderror

                <dl class="mt-5 grid gap-2 text-xs sm:grid-cols-2">
                    @foreach ($roles as $r)
                        <div class="rounded-lg bg-subtle px-3 py-2">
                            <dt class="font-semibold text-fg">{{ $r->label() }}</dt>
                            <dd class="text-fg-muted">{{ $r->description() }}</dd>
                        </div>
                    @endforeach
                </dl>

                @if ($invitations->isNotEmpty())
                    <div class="mt-6">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Pending invitations</h3>
                        <ul class="mt-2 divide-y divide-line rounded-lg border border-line" data-team-invitations>
                            @foreach ($invitations as $invitation)
                                <li class="flex items-center gap-3 px-4 py-3">
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-medium text-fg">{{ $invitation->email }}</p>
                                        <p class="text-xs text-fg-muted">{{ $invitation->role->label() }} · expires
                                            {{ $invitation->expires_at->diffForHumans() }}</p>
                                    </div>
                                    <form method="POST" action="{{ route('teams.invitations.resend', [$team, $invitation]) }}">
                                        @csrf
                                        <x-button variant="ghost" size="sm" icon="lucide:rotate-cw">Resend</x-button>
                                    </form>
                                    <form method="POST" action="{{ route('teams.invitations.destroy', [$team, $invitation]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <x-button variant="ghost" size="sm" icon="lucide:x">Cancel</x-button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </x-card>

            <x-card title="Team name">
                <form method="POST" action="{{ route('teams.update', $team) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    @csrf
                    @method('PATCH')
                    <label class="block flex-1">
                        <span class="sr-only">Team name</span>
                        <input type="text" name="name" value="{{ old('name', $team->name) }}" required maxlength="100"
                            class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                    </label>
                    <x-button variant="secondary" size="sm" icon="lucide:save" class="sm:mb-0.5">Save name</x-button>
                </form>
            </x-card>
        @endif

        <x-card title="{{ $isOwner ? 'Leave or delete team' : 'Leave team' }}" tone="danger">
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" onclick="openConfirmModal('leave-team')"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-line-control bg-surface px-3 py-1.5 text-xs font-semibold text-fg-muted hover:bg-subtle">
                    <iconify-icon icon="lucide:log-out"></iconify-icon>Leave team
                </button>
                @if ($isOwner)
                    <button type="button" onclick="openConfirmModal('delete-team')"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-danger-solid px-3 py-1.5 text-xs font-semibold text-danger-on hover:bg-danger-solid-hover">
                        <iconify-icon icon="lucide:trash-2"></iconify-icon>Delete team
                    </button>
                @endif
            </div>
        </x-card>
    </div>

    <x-confirm-modal id="leave-team" title="Leave {{ $team->name }}?" message="You'll lose access to the team's sites, including ones you created here."
        confirmLabel="Leave team" :action="route('teams.members.destroy', [$team, auth()->user()])" method="DELETE" />
    @if ($isOwner)
        <x-confirm-modal id="delete-team" title="Delete {{ $team->name }}?"
            message="Members lose access. Each site goes back to the person who created it; nothing is deleted from the servers." confirmLabel="Delete team"
            :action="route('teams.destroy', $team)" method="DELETE" />
    @endif
</x-app-layout>
