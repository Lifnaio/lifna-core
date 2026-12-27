{{-- Only for a site on its owner's own server. --}}
@php
    $selectedStaging = (int) old('staging_server_id', $site->staging_server_id ?? 0);
@endphp
<x-card :level="2" id="staging-server" class="scroll-mt-6" title="Staging and previews"
    subtitle="Keep test copies on a different server, so they never use the live site’s memory.">
    @if ($stagingChoices->isEmpty())
        <p class="text-sm text-fg-muted">They run on the same server as the live site. To keep them apart, you need a second server.</p>
        <x-button class="mt-3" variant="secondary" size="sm" icon="lucide:plus" :href="route('servers.create')">Add a server</x-button>
    @else
        <form method="POST" action="{{ route('sites.staging-server.update', $site->slug) }}" class="space-y-4" data-staging-server-form>
            @csrf
            @method('PATCH')
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-fg-muted">Server for staging and previews</span>
                <x-lifna::select name="staging_server_id">
                    <option value="" @selected($selectedStaging === 0)>Same as the live site{{ $site->server ? ' (' . $site->server->name . ')' : '' }}
                    </option>
                    @foreach ($stagingChoices as $choice)
                        <option value="{{ $choice->id }}" @selected($selectedStaging === $choice->id) @disabled(!$choice->canHostNewSites() && $selectedStaging !== $choice->id)>
                            {{ $choice->name . ($choice->canHostNewSites() ? '' : ' (not ready)') }}</option>
                    @endforeach
                </x-lifna::select>
                @error('staging_server_id')
                    <span class="mt-1 block text-xs text-danger-fg">{{ $message }}</span>
                @enderror
            </label>
            @if ($site->environments->contains(fn($env) => !in_array($env->type, ['production', 'update'], true)))
                <label class="flex items-start gap-3 text-sm">
                    <input type="hidden" name="move_existing" value="0">
                    <input type="checkbox" name="move_existing" value="1" @checked(old('move_existing', '1') === '1')
                        class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                    <span>
                        <span class="block font-medium text-fg">Move the copies you already have</span>
                        <span class="mt-0.5 block text-xs leading-5 text-fg-muted">Each one shows its maintenance page while it is copied. The live site is not
                            touched.</span>
                    </span>
                </label>
                @if ($stagingElsewhere !== [])
                    <p class="text-xs text-fg-muted" data-staging-elsewhere>Not on the chosen server yet: {{ implode(', ', $stagingElsewhere) }}.</p>
                @endif
            @endif
            <x-button variant="primary" size="sm" icon="lucide:save">Save staging server</x-button>
        </form>
    @endif
</x-card>
