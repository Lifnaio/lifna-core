@if ($newToken)
    <p class="mt-1 text-fg-muted">Follow the steps at the top of this page.</p>
@elseif ($import['connected'])
    <p class="mt-1 text-fg-muted">Your project is connected and may push. <x-lifna::link :href="$tabLink('ddev')">Manage access</x-lifna::link></p>
@elseif ($verified)
    <p class="mt-1 text-fg-muted">{{ $connection->name }} is connected, but it can only pull. It can keep the token it has.</p>
    @include('sites.data.allow-push')
@elseif ($connection)
    <p class="mt-1 text-fg-muted">
        @if ($connection->failure_reason)
            {{ $connection->name }} could not sign in. {{ $connection->failure_reason }}
        @else
            {{ $connection->name }} has a token, but Lifna hasn’t heard from it yet. Run this to check it:
        @endif
    </p>
    <x-lifna::code-block language="In your project" class="mt-2">ddev lifna status</x-lifna::code-block>
    <p class="mt-2 text-fg-muted">Lost the token? <x-lifna::link :href="$tabLink('ddev')">Replace it</x-lifna::link></p>
@else
    <p class="mt-1 text-fg-muted">Create an access token. Lifna then shows the command that connects your project.</p>
    @include('sites.data.token-form', ['forPush' => true])
@endif
