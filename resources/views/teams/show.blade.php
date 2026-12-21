@php
    $canManage = $role->canManageMembers();
    $isOwner = $role === \App\Enums\TeamRole::Owner;
    $assignable = collect($roles)->filter(fn($r) => $isOwner || $r !== \App\Enums\TeamRole::Owner);
    $subtitle = 'Everyone in ' . $team->name . ' can see its sites. What else they can do depends on their role.';
@endphp
<x-app-layout title="Members">
    <x-lifna::page-header title="Members" :subtitle="$subtitle">
        @if ($canManage)
            <x-slot:actions>
                <x-lifna::button icon="lucide:user-plus" type="button" data-lifna-open="invite-people">Invite people</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <div class="space-y-6">
        @if ($errors->any())
            <x-lifna::alert tone="danger">{{ $errors->first() }}</x-lifna::alert>
        @endif

        <x-lifna::table :caption="'Members of ' . $team->name" data-team-members>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Person</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Role</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Joined</th>
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($members as $member)
                    @php
                        $memberRole = $member->membership->role;
                        $isMe = $member->is(auth()->user());
                        $editable = $canManage && !$isMe && ($isOwner || $memberRole !== \App\Enums\TeamRole::Owner);
                    @endphp
                    <tr class="max-sm:relative" data-team-member="{{ $member->id }}">
                        <td data-primary class="px-4 py-3 max-sm:!pr-10">
                            <span class="font-medium text-fg">{{ $member->name }}</span>
                            @if ($isMe)
                                <x-lifna::badge>You</x-lifna::badge>
                            @endif
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $member->email }}</span>
                        </td>
                        <td data-label="Role" class="px-4 py-3">{{ $memberRole->label() }}</td>
                        <td data-label="Joined" class="px-4 py-3 text-fg-muted">{{ $member->membership->created_at?->format('j M Y') ?? '–' }}</td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            @if ($editable)
                                <x-lifna::dropdown :id="'member-menu-' . $member->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $member->name" align="right" size="sm" variant="ghost">
                                    <x-lifna::dropdown-group label="Role">
                                        @foreach ($assignable as $option)
                                            <x-lifna::dropdown-item :checked="$option === $memberRole"
                                                data-submit-form="member-role-{{ $member->id }}-{{ $option->value }}">{{ $option->label() }}</x-lifna::dropdown-item>
                                        @endforeach
                                    </x-lifna::dropdown-group>
                                    <x-lifna::dropdown-separator />
                                    <x-lifna::dropdown-item icon="lucide:user-minus" :danger="true"
                                        onclick="openConfirmModal('remove-member-{{ $member->id }}')">Remove from team…</x-lifna::dropdown-item>
                                </x-lifna::dropdown>
                                @foreach ($assignable as $option)
                                    <form id="member-role-{{ $member->id }}-{{ $option->value }}" method="POST"
                                        action="{{ route('teams.members.update', [$team, $member]) }}" class="hidden">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="role" value="{{ $option->value }}">
                                    </form>
                                @endforeach
                                <x-confirm-modal id="remove-member-{{ $member->id }}" title="Remove {{ $member->name }} from {{ $team->name }}?"
                                    message="They lose access to the team's sites straight away. You can invite them again later."
                                    confirmLabel="Remove from team" :action="route('teams.members.destroy', [$team, $member])" method="DELETE" />
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>

        @if ($canManage && $invitations->isNotEmpty())
            <section aria-labelledby="invitations-h">
                <h2 id="invitations-h" class="mb-3 text-sm font-semibold text-fg">Waiting to join</h2>
                <x-lifna::table caption="Pending invitations" data-team-invitations>
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Email</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Role</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Link expires</th>
                            <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($invitations as $invitation)
                            <tr>
                                <td data-primary class="px-4 py-3">{{ $invitation->email }}</td>
                                <td data-label="Role" class="px-4 py-3">{{ $invitation->role->label() }}</td>
                                <td data-label="Link expires" class="px-4 py-3 text-fg-muted">{{ $invitation->expires_at->diffForHumans() }}</td>
                                <td data-label="Actions" class="px-4 py-3 sm:text-right">
                                    <div class="flex flex-wrap gap-1 sm:justify-end">
                                        <form method="POST" action="{{ route('teams.invitations.resend', [$team, $invitation]) }}">
                                            <x-lifna::button variant="ghost" size="sm">Resend</x-lifna::button>
                                            @csrf
                                        </form>
                                        <form method="POST" action="{{ route('teams.invitations.destroy', [$team, $invitation]) }}">
                                            <x-lifna::button variant="ghost" size="sm">Cancel invite</x-lifna::button>
                                            @csrf
                                            @method('DELETE')
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            </section>
        @endif

        <section aria-labelledby="roles-h">
            <h2 id="roles-h" class="mb-3 text-sm font-semibold text-fg">What each role can do</h2>
            <dl class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">
                @foreach ($roles as $r)
                    <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 px-4 py-2.5">
                        <dt class="font-medium text-fg">{{ $r->label() }}</dt>
                        <dd class="text-fg-muted">{{ $r->description() }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <x-lifna::card title="Team" :level="2">
            @if ($canManage)
                <form method="POST" action="{{ route('teams.update', $team) }}" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-0 flex-1">
                        <x-lifna::label for="team-name">Team name</x-lifna::label>
                        <x-lifna::input id="team-name" name="name" :value="old('name', $team->name)" required maxlength="100" />
                    </div>
                    <x-lifna::button variant="secondary">Save name</x-lifna::button>
                    @csrf
                    @method('PATCH')
                </form>
            @endif
            <div @class([
                'flex flex-wrap items-center justify-between gap-3',
                'mt-5 border-t border-line pt-4' => $canManage,
            ])>
                <p class="text-sm text-fg-muted">
                    {{ $isOwner ? 'Leaving keeps the team for everyone else. Deleting the team removes it for everyone in it.' : 'Leaving removes your access to the team\'s sites.' }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <x-lifna::button variant="secondary" size="sm" type="button" onclick="openConfirmModal('leave-team')">Leave team…</x-lifna::button>
                    @if ($isOwner)
                        <x-lifna::button variant="danger" size="sm" type="button"
                            onclick="openConfirmModal('delete-team')">{{ __('Delete team…') }}</x-lifna::button>
                    @endif
                </div>
            </div>
        </x-lifna::card>
    </div>

    @if ($canManage)
        <x-lifna::dialog id="invite-people" title="Invite people" description="They get an email with a link that works for 7 days.">
            <form id="invite-form" method="POST" action="{{ route('teams.invitations.store', $team) }}" class="space-y-4">
                <div>
                    <x-lifna::label for="invite-email">Email address</x-lifna::label>
                    <x-lifna::input id="invite-email" name="email" type="email" :value="old('email')" required placeholder="name@example.com"
                        :error="$errors->get('email')" />
                </div>
                <div>
                    <x-lifna::label for="invite-role">Role</x-lifna::label>
                    <x-lifna::select id="invite-role" name="role">
                        @foreach ($assignable as $option)
                            <option value="{{ $option->value }}" @selected(old('role', 'developer') === $option->value)>{{ $option->label() }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                @csrf
            </form>
            <x-slot:footer>
                <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                <x-lifna::button form="invite-form" icon="lucide:send">Send invite</x-lifna::button>
            </x-slot:footer>
        </x-lifna::dialog>
        @if ($errors->has('email'))
            <script>
                document.addEventListener('DOMContentLoaded', () => document.getElementById('invite-people')?.showModal());
            </script>
        @endif
    @endif

    <x-confirm-modal id="leave-team" title="Leave {{ $team->name }}?" message="You'll lose access to the team's sites, including ones you created here."
        confirmLabel="Leave team" :action="route('teams.members.destroy', [$team, auth()->user()])" method="DELETE" />
    @if ($isOwner)
        <x-confirm-modal id="delete-team" title="Delete {{ $team->name }}?"
            message="Members lose access. Each site goes back to the person who created it; nothing is deleted from the servers." confirmLabel="Delete team"
            :action="route('teams.destroy', $team)" method="DELETE" />
    @endif
</x-app-layout>
