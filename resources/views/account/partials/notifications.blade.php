@php
    /** @var array{configured: bool, current: ?\App\Models\PushDevice, devices: list<array<string, mixed>>, attention: \App\Services\Notifications\Attention, groups: array<string, string>} $notifications */
    ['configured' => $configured, 'current' => $current, 'devices' => $devices, 'attention' => $attention, 'groups' => $groups] = $notifications;
    $setting = $attention->setting;
    $total = count($attention->incidents);
    $categoryRows = array_map(
        fn(\App\Enums\IncidentCategory $category): array => [
            'label' => $category->label(),
            'description' => $category->description(),
            'fields' => ['on' => ['name' => "categories[{$category->value}]", 'checked' => $setting->wantsCategory($category)]],
        ],
        \App\Enums\IncidentCategory::cases(),
    );
    $groupRows = [];
    foreach ($groups as $key => $name) {
        $groupRows[] = ['label' => $name, 'fields' => ['on' => ['name' => "groups[{$key}]", 'checked' => $setting->wantsGroup($key)]]];
    }
@endphp
<div data-notification-settings>
    <x-lifna::settings-section title="Push notifications" description="News of something that needs you, even when Lifna Cloud is closed.">
        @if ($configured)
            <x-lifna::push-device app="Lifna Cloud" :device="$current?->name" :registered="(bool) $current?->isReachable()" />
        @else
            <x-lifna::settings-row label="This device" description="Push notifications are not set up on this Lifna installation. Its operator can turn them on.">
                <x-lifna::badge>Not available</x-lifna::badge>
            </x-lifna::settings-row>
        @endif
        @if ($devices !== [])
            <div class="p-4 sm:px-5">
                <h3 class="mb-3 text-sm font-medium text-fg">Your devices</h3>
                <x-lifna::device-list :devices="$devices" remove-label="Stop notifications on :name" />
            </div>
        @endif
    </x-lifna::settings-section>

    <x-lifna::settings-section id="attention" title="Needs you now"
        description="Open problems on sites and servers you can change. Related problems count once, and each one goes when it is fixed.">
        @forelse ($attention->incidents as $incident)
            <div class="px-4 py-3 sm:px-5">
                <x-lifna::link :href="$incident->url" class="text-sm font-medium">{{ $incident->title }}</x-lifna::link>
                <p class="mt-0.5 text-sm text-fg-muted">{{ $incident->subject . ' · ' . $incident->detail }}</p>
            </div>
        @empty
            <p class="flex items-center gap-2 px-4 py-4 text-sm text-fg-muted sm:px-5">
                <iconify-icon icon="lucide:circle-check" class="text-base text-success-fg" aria-hidden="true"></iconify-icon>
                Nothing needs you right now.
            </p>
        @endforelse
    </x-lifna::settings-section>

    <form method="POST" action="{{ route('notifications.update') }}">
        <x-lifna::settings-section title="What to tell you about" description="Applies to every device, and to the number on the app icon.">
            <x-lifna::settings-row for="badge_enabled" label="Number on the app icon"
                description="How many things need you. Works on iPhone, iPad, Mac and Windows once Lifna Cloud is installed. Android shows a dot instead.">
                <x-lifna::toggle id="badge_enabled" name="badge_enabled" value="1" :checked="$setting->badge_enabled" aria-describedby="badge_enabled-description" />
            </x-lifna::settings-row>
            <x-lifna::settings-row for="show_names" label="Show site and server names" description="Off by default, because anyone can read a locked screen.">
                <x-lifna::toggle id="show_names" name="show_names" value="1" :checked="$setting->show_names" aria-describedby="show_names-description" />
            </x-lifna::settings-row>
            <x-lifna::preference-grid :columns="['on' => 'Tell me']" :rows="$categoryRows" />
            @if (count($groupRows) > 1)
                <x-lifna::preference-grid :columns="['on' => 'Tell me']" :rows="$groupRows" />
            @endif
            <x-slot:footer>
                <span>Finished deployments and backups never notify you.</span>
                <x-lifna::button>Save</x-lifna::button>
            </x-slot:footer>
        </x-lifna::settings-section>
        @csrf
        @method('PATCH')
    </form>
</div>
