{{-- Working on the site from your own computer. Once a project has connected, what you do every day comes first. --}}
@php
    $isProduction = $selectedEnvironment->isProduction();
    $showSetup = !$connection && !$newToken;
    $canPush = $connection?->allows('push') ?? false;
@endphp
<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]" data-data-panel="ddev">
    <div class="min-w-0 space-y-6">
        @includeWhen($newToken, 'sites.data.new-token')

        @if ($connection && !$newToken)
            @include('sites.data.connection')

            <x-lifna::card :title="'Pull from ' . $environmentName" :level="2" data-ddev-pull>
                <p class="text-sm text-fg-muted">Copies the database and public files of <strong class="font-medium text-fg">{{ $site->name }},
                        {{ $environmentName }}</strong> into the project you run it in. Code comes from Git.</p>
                <p class="mt-2 text-sm text-fg-muted" data-local-replaced><strong class="font-medium text-fg">Your local database and public files are
                        replaced.</strong>
                    Run <code class="font-mono text-xs">ddev snapshot</code> first to keep the database you have.</p>
                <x-lifna::code-block language="In your project" class="mt-3">ddev pull lifna</x-lifna::code-block>
                <p class="mt-2 text-xs text-fg-muted">DDEV asks before it starts, and Enter means yes. Add <code class="font-mono">--skip-files</code> or <code
                        class="font-mono">--skip-db</code> to copy only one part.</p>
            </x-lifna::card>

            <x-lifna::card :title="'Push to ' . $environmentName" :level="2" data-ddev-push="{{ $canPush ? 'allowed' : 'off' }}">
                @if ($canPush)
                    @includeWhen($isProduction, 'sites.data.production-lock')
                    <div @class(['mt-4 border-t border-line pt-4' => $isProduction])>
                        @include('sites.data.push')
                    </div>
                @else
                    <p class="text-sm text-fg-muted">{{ $connection->name }} can only pull. A push sends your local database and files here and replaces what
                        {{ $environmentName }} has. To deploy code, push it to Git instead.</p>
                    @include('sites.data.allow-push')
                @endif
            </x-lifna::card>
        @endif

        @if ($showSetup)
            <x-lifna::card title="Connect a local project" :level="2" data-ddev-setup>
                @include('sites.data.setup')
            </x-lifna::card>
        @else
            <x-lifna::disclosure title="Connect another project" :level="2" summary="Each project and computer gets its own token." :open="$errors->hasAny(['name', 'expires_in_days', 'abilities']) && !$newToken"
                data-ddev-setup>
                <div class="p-4 sm:p-5">@include('sites.data.setup')</div>
            </x-lifna::disclosure>
        @endif

        <x-lifna::disclosure title="New to DDEV?" :level="2" summary="Get the site running on your computer first." data-ddev-beginner>
            <ol class="list-decimal space-y-2 py-4 pl-9 pr-4 text-sm text-fg-muted sm:pr-5">
                <li><x-lifna::link href="https://ddev.com/get-started/" target="_blank" rel="noopener">Install DDEV</x-lifna::link> and Docker. It runs Drupal
                    on your own computer.</li>
                <li>Clone the site’s repository{{ $site->git_remote_url ? '' : '. Connect one under Settings first if the site has none' }}.</li>
                <li>If the project has no <code class="font-mono text-xs">.ddev</code> folder, run <code class="font-mono text-xs">ddev config</code> in it with
                    the versions below.</li>
                <li>Run <code class="font-mono text-xs">ddev start</code>, then <code class="font-mono text-xs">ddev composer install</code>.</li>
                <li>Connect the project to Lifna, pull, and open it with <code class="font-mono text-xs">ddev launch</code>. Sign in with <code
                        class="font-mono text-xs">ddev drush uli</code>.</li>
            </ol>
        </x-lifna::disclosure>

        <x-lifna::disclosure title="Match {{ $environmentName }}’s versions" :level="2" :summary="'PHP ' . $runtime['php_version'] . ', ' . $runtime['database_label']" data-ddev-runtime>
            <div class="p-4 text-sm text-fg-muted sm:p-5">
                <p>Lifna never changes your <code class="font-mono text-xs">.ddev/config.yaml</code>. To run the same versions, compare these lines with yours.
                </p>
                <x-lifna::code-block filename=".ddev/config.yaml" class="mt-3">{{ $runtime['yaml'] }}</x-lifna::code-block>
                <p class="mt-3">DDEV won’t change the version of a database that has data in it. Run <code class="font-mono text-xs">ddev delete</code> first,
                    which removes your local database, then start and pull again.</p>
                @if ($site->redis_enabled)
                    <p class="mt-2">This site uses Redis. Add it locally with <code class="font-mono text-xs">ddev add-on get ddev/ddev-redis</code>.</p>
                @endif
            </div>
        </x-lifna::disclosure>

        <x-lifna::disclosure title="Troubleshooting" :level="2" summary="Tokens, versions and copies that stop part-way." data-ddev-troubleshooting>
            <dl class="divide-y divide-line text-sm">
                @foreach ($troubleshooting as $problem => $answer)
                    <div class="px-4 py-3 sm:px-5">
                        <dt class="font-medium text-fg">{{ $problem }}</dt>
                        <dd class="mt-0.5 text-fg-muted">{{ $answer }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-lifna::disclosure>
    </div>

    <aside class="min-w-0 space-y-6" aria-label="About DDEV access">
        @include('sites.data.access')
        <x-lifna::card title="Personal data" :level="2">
            <p class="text-fg-muted">
                @if ($scrubbed)
                    When you pull Production, Lifna removes email addresses, passwords, sessions, logs and form submissions before the copy leaves. Other
                    fields,
                    such as orders, stay.
                @else
                    Nothing is removed from this copy. It can hold personal data, so look after it.
                @endif
            </p>
        </x-lifna::card>
    </aside>
</div>
