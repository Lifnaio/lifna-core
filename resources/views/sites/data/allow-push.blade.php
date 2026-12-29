{{-- Lets a project that is already connected push too, without a second token. --}}
<form method="POST" action="{{ route('sites.local-access-tokens.update', [$site->slug, $connection]) }}" class="mt-3" data-allow-push>
    @csrf @method('PATCH')
    @foreach (array_diff($connection->abilities ?? [], ['push']) as $ability)
        <input type="hidden" name="abilities[]" value="{{ $ability }}">
    @endforeach
    <input type="hidden" name="abilities[]" value="push">
    <x-lifna::button variant="secondary" icon="lucide:upload" class="max-sm:h-auto max-sm:min-h-8 max-sm:whitespace-normal max-sm:py-1.5">Let
        {{ $connection->name }} push to {{ $environmentName }}</x-lifna::button>
</form>
