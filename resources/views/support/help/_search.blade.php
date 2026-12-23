<form method="GET" action="{{ route('support.help.index') }}" role="search" class="flex gap-2">
    <div class="min-w-0 flex-1">
        <x-lifna::search-input id="help-search" name="q" :value="$query ?? ''" :label="$placeholder ?? 'Search the guides, for example domain, backup, drush'" />
    </div>
    <x-lifna::button variant="secondary" type="submit">Search</x-lifna::button>
</form>
