{{-- Production takes an upload only while someone who may delete the site has opened it, whatever a token allows. --}}
@php($uploadsOpen = $selectedEnvironment->acceptsDataUploads())
<div data-production-lock="{{ $uploadsOpen ? 'open' : 'locked' }}">
    <p class="text-fg-muted">
        @if ($uploadsOpen)
            Uploads are allowed until {{ $selectedEnvironment->data_uploads_allowed_until->format('H:i T') }}, then Production locks itself again.
        @else
            Production’s data is locked, whatever a token allows. Open it for an hour, just before you push.
        @endif
    </p>
    @can('delete', $site)
        <form method="POST" action="{{ route('environments.data-uploads.store', [$site->slug, $selectedEnvironment->id]) }}" class="mt-3" data-import-window>
            @csrf
            @if ($uploadsOpen)
                @method('DELETE')
            @endif
            <x-lifna::button variant="secondary" :icon="$uploadsOpen ? 'lucide:lock' : 'lucide:lock-open'">{{ $uploadsOpen ? 'Lock Production now' : 'Allow uploads for an hour' }}</x-lifna::button>
        </form>
    @else
        <p class="mt-2 text-xs text-fg-muted">Ask the site’s owner to open it.</p>
    @endcan
</div>
