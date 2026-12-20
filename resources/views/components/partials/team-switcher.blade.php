@props(['id', 'teams', 'variant' => 'inline', 'class' => ''])
{{-- Lists teams like the workspace switcher, but each choice submits its switch form: changing team is a POST. --}}
<x-lifna::workspace-switcher :id="$id" :variant="$variant" kind="team" :current="$teams['current']" :class="$class" data-team-switcher>
    <x-lifna::dropdown-group label="Teams" :id="$id . '-teams'">
        @foreach ($teams['teams'] as $index => $team)
            <x-lifna::dropdown-item :checked="$team['current']" :description="$team['description']"
                data-submit-form="team-switch-{{ $index }}">{{ $team['name'] }}</x-lifna::dropdown-item>
        @endforeach
    </x-lifna::dropdown-group>
    <x-lifna::dropdown-separator />
    @if ($teams['settings'])
        <x-lifna::dropdown-item :href="$teams['settings']" icon="lucide:settings">Team settings and members</x-lifna::dropdown-item>
    @endif
    <x-lifna::dropdown-item :href="route('teams.create')" icon="lucide:plus">Create team</x-lifna::dropdown-item>
</x-lifna::workspace-switcher>
