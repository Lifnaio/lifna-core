{{-- blade-formatter-disable --}}
<x-mail::message>
# {{ $heading }}

{{ $intro }}

<x-mail::panel>
**Site:** {{ $site->name }}<br>
**Severity:** {{ $severity_label ?? 'Not rated by the advisory' }}@if ($urgent) — review this as soon as you can.@endif
</x-mail::panel>

@if ($reason)
## {{ $reason_label }}

{{ $reason }}@if ($reason_trimmed) The full details are on the update run page.@endif

@endif
@if ($packages !== [])
## {{ count($packages) === 1 ? 'Affected package' : 'Affected packages' }}

@foreach ($packages as $package)
### {{ $package['name'] }}

**{{ $package['count'] }} {{ Str::plural('advisory', $package['count']) }}:** {{ $package['breakdown'] }}@if ($package['from'] && $package['to'])<br>
Update: {{ $package['from'] }} → {{ $package['to'] }}@elseif ($package['from'])<br>
Installed: {{ $package['from'] }}@elseif ($package['to'])<br>
Fixed in: {{ $package['to'] }}@endif


@foreach ($package['advisories'] as $advisory)
- **{{ $advisory['severity'] }}:** {{ $advisory['title'] !== '' ? $advisory['title'] : 'Security advisory' }} (@if ($advisory['url'])[{{ $advisory['label'] }}]({{ $advisory['url'] }})@else{{ $advisory['label'] }}@endif)
@endforeach
@if ($package['more'] > 0)
- {{ $package['more'] }} more {{ Str::plural('advisory', $package['more']) }} on the update run page
@endif

@endforeach
@endif
@if ($major_upgrades !== [])
## Major version upgrade

Only a new major version fixes this advisory, so Lifna upgraded:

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
