{{-- blade-formatter-disable --}}
<x-mail::message>
# {{ $heading }}

{{ $intro }}

<x-mail::panel>
**Site:** {{ $site->name }}<br>
**Severity:** {{ $severity_label ?? 'Not rated by the advisory' }}@if ($urgent) — review this as soon as you can.@endif
</x-mail::panel>

@if ($findings !== [])
## Advisories

<x-mail::table>
| Package | Update | Severity | Advisory |
| :------ | :----- | :------- | :------- |
@foreach ($findings as $finding)
| {{ $finding['package'] }} | {{ $finding['from'] ?: '?' }} → {{ $finding['to'] ?: 'latest safe' }} | {{ $finding['severity'] }} | @if ($finding['advisory_url'])[{{ $finding['advisory'] }}]({{ $finding['advisory_url'] }})@else{{ $finding['advisory'] }}@endif @if ($finding['title'] !== '')<br>{{ $finding['title'] }}@endif |
@endforeach
</x-mail::table>
@endif

@if ($reason)
## {{ $reason_label }}

{{ $reason }}
@endif

@if ($major_upgrades !== [])
## Major version upgrade

Only a new major version fixes this advisory, so Pilot upgraded:

@foreach ($major_upgrades as $upgrade)
- {{ $upgrade }}
@endforeach

Major versions can change behaviour. Check the upgrade notes and test the affected features before merging. This pull request will not be merged automatically.
@endif

@if ($config_changes !== [])
## Configuration changes

@foreach ($config_changes as $change)
- {{ $change }}
@endforeach
@endif

@foreach ($notes as $note)
{{ $note }}<br>
@endforeach

<x-mail::button :url="$run_url" :color="$urgent ? 'error' : 'primary'">
{{ $action_text }}
</x-mail::button>

@if ($pull_request_url)
Pull request: [{{ $pull_request_url }}]({{ $pull_request_url }})
@endif

Thanks,<br>
The Lifna team

<x-slot:subcopy>
If the "{{ $action_text }}" button does not work, copy and paste this URL into your browser:
<span class="break-all">[{{ $run_url }}]({{ $run_url }})</span>
</x-slot:subcopy>
</x-mail::message>
