@php
    /** @var array{presets: array<string, array{web_mb: int, database_mb: int|null, cache_mb: int|null}>, neighbours: int} $resourcePresets */
    $presets = $resourcePresets['presets'];
    $neighbours = $resourcePresets['neighbours'];
    $current = old('resource_preset', $site->resource_preset->value);
    $gb = fn(int $mb): string => $mb < 1024 ? $mb . ' MB' : rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.') . ' GB';
    $amounts = fn(array $sizes): string => implode(
        ' · ',
        array_filter([
            'PHP ' . $gb($sizes['web_mb']),
            $sizes['database_mb'] === null ? null : 'MariaDB ' . $gb($sizes['database_mb']),
            $sizes['cache_mb'] === null ? null : 'Valkey ' . $gb($sizes['cache_mb']),
        ]),
    );
    $spare = collect($presets)->unique()->count() > 1;
@endphp
<x-card :level="2" id="resources" class="scroll-mt-6" title="Memory and CPU"
    subtitle="How the live site’s share of its server is split between its services.">
    <form method="POST" action="{{ route('sites.resources.update', $site->slug) }}" class="space-y-4" data-resources-form>
        @csrf
        @method('PATCH')
        <fieldset>
            <legend class="sr-only">Memory and CPU</legend>
            <div class="grid gap-3 lg:grid-cols-3">
                @foreach (\App\Enums\ResourcePreset::cases() as $preset)
                    <x-lifna::choice-card name="resource_preset" :value="$preset->value" :checked="$current === $preset->value" :label="$preset->label()" :description="$preset->description()" :meta="$amounts($presets[$preset->value])" />
                @endforeach
            </div>
        </fieldset>
        @error('resource_preset')
            <p class="text-xs text-danger-fg">{{ $message }}</p>
        @enderror
        <p class="text-xs text-fg-muted">
            @if (!$spare)
                This server has no memory to spare, so {{ $neighbours > 0 ? 'every choice gives the same amounts' : 'the choice only changes CPU priority' }}
                until it is a bigger size.
            @elseif ($neighbours > 0)
                These are limits, and MariaDB needs a little more on top. {{ $neighbours === 1 ? 'One other site shares' : $neighbours . ' other sites share' }}
                this server and
                {{ $neighbours === 1 ? 'keeps its' : 'keep their' }} own share whatever you choose. CPU priority is the same for every site.
            @else
                These are limits, and MariaDB needs a little more on top. The choice also decides whether the database or PHP goes first when the server’s CPU
                is busy.
            @endif
        </p>
        <x-button variant="primary" size="sm" icon="lucide:save">Save</x-button>
    </form>
</x-card>
