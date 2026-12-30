<ol class="space-y-5 text-sm">
    <li class="flex gap-3">
        @include('sites.data.step', ['number' => 1, 'done' => false])
        <div class="min-w-0 flex-1">
            <h3 class="font-medium text-fg">Install the Lifna add-on</h3>
            @include('sites.data.install')
        </div>
    </li>
    <li class="flex gap-3">
        @include('sites.data.step', ['number' => 2, 'done' => false])
        <div class="min-w-0 flex-1">
            <h3 class="font-medium text-fg">Connect to {{ $environmentName }}</h3>
            <p class="mt-1 text-fg-muted">Create an access token. Lifna then shows the command that connects your project.</p>
            @include('sites.data.token-form')
        </div>
    </li>
    <li class="flex gap-3">
        @include('sites.data.step', ['number' => 3, 'done' => false])
        <div class="min-w-0 flex-1">
            <h3 class="font-medium text-fg">Pull the database and public files</h3>
            <p class="mt-1 text-fg-muted">They replace the ones in your DDEV project.</p>
            <x-lifna::code-block language="In your project" class="mt-2">ddev pull lifna</x-lifna::code-block>
        </div>
    </li>
</ol>
