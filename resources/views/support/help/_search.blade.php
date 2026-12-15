<form method="GET" action="{{ route('support.help.index') }}" role="search" class="relative">
    <label for="help-search" class="sr-only">Search help articles</label>
    <iconify-icon icon="lucide:search" class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-lg text-slate-400"></iconify-icon>
    <input id="help-search" name="q" type="search" value="{{ $query ?? '' }}"
        placeholder="{{ $placeholder ?? 'Search help, e.g. domain, deploy, backup' }}"
        class="block w-full rounded-lg border-slate-300 py-2.5 pl-10 pr-24 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
    <button type="submit"
        class="absolute right-1.5 top-1/2 -translate-y-1/2 rounded-md bg-purple-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-purple-800">Search</button>
</form>
