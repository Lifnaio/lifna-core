<form method="GET" action="{{ route('support.help.index') }}" role="search" class="relative">
    <label for="help-search" class="sr-only">Search help articles</label>
    <iconify-icon icon="lucide:search" class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-lg text-fg-subtle"></iconify-icon>
    <input id="help-search" name="q" type="search" value="{{ $query ?? '' }}"
        placeholder="{{ $placeholder ?? 'Search help, e.g. domain, deploy, backup' }}"
        class="block w-full rounded-lg border-line-control py-2.5 pl-10 pr-24 text-sm shadow-sm focus:border-accent focus:ring-accent">
    <button type="submit"
        class="absolute right-1.5 top-1/2 -translate-y-1/2 rounded-md bg-accent-solid px-3 py-1.5 text-xs font-semibold text-accent-on hover:bg-accent-solid-hover">Search</button>
</form>
