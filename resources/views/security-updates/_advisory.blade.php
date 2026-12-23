@if ($finding->advisory_url)
    <x-lifna::link :href="$finding->advisory_url" :external="true" :subtle="true">{{ $finding->shortTitle() ?: $finding->advisory_id }}</x-lifna::link>
@else
    {{ $finding->shortTitle() ?: $finding->advisory_id }}
@endif
