@php
    $canManage = $role->canManageMembers();
    $isOwner = $role === \App\Enums\TeamRole::Owner;
    $leaveDescription = $isOwner
        ? 'Keeps the team for everyone else. You lose access to its sites.'
        : 'You lose access to the team\'s sites, including ones you created here.';
    $deleteDescription = 'Members lose access. Each site goes back to the person who created it; nothing is deleted from the servers.';
@endphp
<x-app-layout title="Team settings">
    <x-lifna::page-header title="Team settings" subtitle="The name everyone in the team sees, and what happens if you leave or delete it." />

    <div data-team-settings>
        <x-lifna::settings-section id="team-details" title="Team" description="Shown in the team switcher and on invitations.">
            @if ($canManage)
                <x-lifna::settings-row label="Team name" for="team-name" :stacked="true">
                    <form method="POST" action="{{ route('teams.update', $team) }}" class="flex flex-wrap items-end gap-3">
                        <div class="min-w-0 flex-1">
                            <x-lifna::input id="team-name" name="name" :value="old('name', $team->name)" required maxlength="100" :error="$errors->get('name')" />
                        </div>
                        <x-lifna::button variant="secondary">Save name</x-lifna::button>
                        @method('PATCH')
                        @csrf
                    </form>
                </x-lifna::settings-row>
            @else
                <x-lifna::settings-row label="Team name" :description="$team->name" />
            @endif
            <x-lifna::settings-row label="Sites" :description="trans_choice('{0} No sites yet|{1} 1 site|[2,*] :count sites', $siteCount)">
                <x-lifna::button variant="ghost" size="sm" :href="route('sites.index')">Open</x-lifna::button>
            </x-lifna::settings-row>
            <x-lifna::settings-row label="Billing" description="Plans, invoices and payment details are on Usage and billing.">
                <x-lifna::button variant="ghost" size="sm" :href="route('workspace.usage')">Open</x-lifna::button>
            </x-lifna::settings-row>
        </x-lifna::settings-section>

        <x-lifna::settings-section id="team-leave" title="Leave or delete" :description="$isOwner ? 'Only the owner can delete the team.' : null" :danger="true">
            <x-lifna::settings-row :label="'Leave ' . $team->name" :description="$leaveDescription">
                <x-lifna::button variant="secondary" size="sm" type="button" onclick="openConfirmModal('leave-team')">Leave team…</x-lifna::button>
            </x-lifna::settings-row>
            @if ($isOwner)
                <x-lifna::settings-row :label="'Delete ' . $team->name" :description="$deleteDescription">
                    <x-lifna::button variant="danger" size="sm" type="button" onclick="openConfirmModal('delete-team')">Delete team…</x-lifna::button>
                </x-lifna::settings-row>
            @endif
        </x-lifna::settings-section>
    </div>

    <x-confirm-modal id="leave-team" title="Leave {{ $team->name }}?" message="You'll lose access to the team's sites, including ones you created here."
        confirmLabel="Leave team" :action="route('teams.members.destroy', [$team, auth()->user()])" method="DELETE" />
    @if ($isOwner)
        <x-confirm-modal id="delete-team" title="Delete {{ $team->name }}?" :message="$deleteDescription" confirmLabel="Delete team" :action="route('teams.destroy', $team)"
            method="DELETE" />
    @endif
</x-app-layout>
