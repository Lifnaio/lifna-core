{{--
    Bringing an existing site's database and files here. The code comes from Git, so this is the other half of a move,
    and it works on every environment. Each step reads what has been done already.
--}}
@php
    $isProduction = $selectedEnvironment->isProduction();
    $uploadsOpen = $selectedEnvironment->acceptsDataUploads();
    $last = $import['last'];
    $running = in_array($last?->status, ['pending', 'running'], true);
    [$lastTone, $lastTitle] = match (true) {
        $running => ['info', 'An upload to ' . $environmentName . ' is under way'],
        $last?->status === 'success' => ['success', $environmentName . ' has your database and files'],
        default => ['danger', 'The last upload to ' . $environmentName . ' did not finish'],
    };
    $loadCommands = "ddev import-db --file=database.sql.gz\nddev import-files --source=files.tar.gz";
    $steps = [
        ['load', 'Load your current site into DDEV', false],
        ['addon', 'Add Lifna to the project', false],
        ['token', 'Connect the project to ' . $environmentName, $import['hasToken']],
        ...$isProduction ? [['allow', 'Allow uploads to Production', $uploadsOpen]] : [],
        ['send', 'Send the database and files', $last?->status === 'success'],
    ];
@endphp
<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]" data-export-panel="import" data-import-target="{{ $selectedEnvironment->slug }}">
    <div class="min-w-0 space-y-6">
        @includeWhen($newToken, 'sites.partials.new-ddev-token')

        @if ($last && !$newToken)
            <x-lifna::alert :tone="$lastTone" :title="$lastTitle" data-last-upload="{{ $last->status }}">
                {{ $last->message }}
                <x-lifna::link :href="route('actions.show', [$site->slug, $last->id])">See the details</x-lifna::link>
            </x-lifna::alert>
        @endif

        <x-lifna::card :title="'Add a database and files to ' . $environmentName" :level="2"
            subtitle="Your code comes from Git. The database and public files come from your own computer, with DDEV.">
            <ol class="space-y-6 text-sm" data-import-steps>
                @foreach ($steps as [$key, $title, $done])
                    <li class="flex gap-3" data-import-step="{{ $key }}" data-state="{{ $done ? 'done' : 'todo' }}">
                        <span aria-hidden="true" @class([
                            'flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border text-xs font-semibold',
                            'border-success text-success-fg' => $done,
                            'border-line-strong text-fg' => !$done,
                        ])>
                            @if ($done)
                                <iconify-icon icon="lucide:check"></iconify-icon>
                            @else
                                {{ $loop->iteration }}
                            @endif
                        </span>
                        <div class="min-w-0 flex-1">
                            <h3 class="font-medium text-fg">{{ $title }}@if ($done)
                                    <span class="sr-only"> (done)</span>
                                @endif
                            </h3>
                            @switch($key)
                                @case('load')
                                    <p class="mt-1 text-fg-muted">Export the database and public files from where the site is now, then load them into your
                                        local project. Skip this if your local copy is up to date, or <x-lifna::link href="https://ddev.com/get-started/"
                                            target="_blank" rel="noopener">install DDEV</x-lifna::link> first if you don’t have it.</p>
                                    <x-lifna::code-block language="In your project" class="mt-2">{{ $loadCommands }}</x-lifna::code-block>
                                @break

                                @case('addon')
                                    <x-lifna::code-block language="In your project" class="mt-2">{{ $installCommands }}</x-lifna::code-block>
                                @break

                                @case('token')
                                    <p class="mt-1 text-fg-muted">
                                        {{ $import['hasToken'] ? 'A token that can upload already exists. Create another if you don’t have it to hand.' : 'Create an access token. Lifna then shows the command that connects your project.' }}
                                    </p>
                                    <form method="POST" action="{{ route('sites.local-access-tokens.store', $site->slug) }}" class="mt-3" data-import-token>
                                        @csrf
                                        <input type="hidden" name="environment_id" value="{{ $selectedEnvironment->id }}">
                                        <input type="hidden" name="name" value="Move data to {{ $environmentName }}">
                                        <input type="hidden" name="abilities[]" value="pull">
                                        <input type="hidden" name="abilities[]" value="push">
                                        <input type="hidden" name="expires_in_days" value="7">
                                        <x-lifna::button class="max-sm:h-auto max-sm:min-h-8 max-sm:whitespace-normal max-sm:py-1.5" :variant="$import['hasToken'] ? 'secondary' : 'primary'"
                                            icon="lucide:key-round">Create token for
                                            {{ $environmentName }}</x-lifna::button>
                                    </form>
                                    <p class="mt-2 text-xs text-fg-muted">It works for 7 days and can replace the database and files of {{ $environmentName }}
                                        only.</p>
                                @break

                                @case('allow')
                                    <p class="mt-1 text-fg-muted">
                                        @if ($uploadsOpen)
                                            Uploads are allowed until {{ $selectedEnvironment->data_uploads_allowed_until->format('H:i T') }}, then
                                            Production locks itself again.
                                        @else
                                            Production’s data is locked. Unlock it for an hour, just before you send.
                                        @endif
                                    </p>
                                    @can('delete', $site)
                                        <form method="POST" action="{{ route('environments.data-uploads.store', [$site->slug, $selectedEnvironment->id]) }}"
                                            class="mt-3" data-import-window>
                                            @csrf
                                            @if ($uploadsOpen)
                                                @method('DELETE')
                                            @endif
                                            <x-lifna::button variant="secondary"
                                                :icon="$uploadsOpen ? 'lucide:lock' : 'lucide:lock-open'">{{ $uploadsOpen ? 'Lock Production now' : 'Allow uploads for an hour' }}</x-lifna::button>
                                        </form>
                                    @else
                                        <p class="mt-2 text-xs text-fg-muted">Ask the site’s owner to allow it.</p>
                                    @endcan
                                @break

                                @case('send')
                                    <p class="mt-1 text-fg-muted">This replaces the database and public files of <strong
                                            class="font-medium text-fg">{{ $site->name }}, {{ $environmentName }}</strong>.
                                        {{ $import['backsUp'] ? 'Lifna takes a backup first, and puts it back if Drupal doesn’t start.' : 'Take a backup first if there is anything here you want to keep.' }}
                                    </p>
                                    <x-lifna::code-block language="In your project" class="mt-2">{{ $import['command'] }}</x-lifna::code-block>
                                @break
                            @endswitch
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-lifna::card>
    </div>

    <aside class="min-w-0 space-y-6" aria-label="About moving a site">
        <x-lifna::card title="Your current site stays as it is" :level="2">
            <p class="text-fg-muted">Visitors keep seeing it until you change your domain’s DNS record. When the data is here, check the site at its Lifna
                address first.</p>
            <div class="mt-3 flex flex-col items-start gap-2">
                <x-lifna::link :href="route('environments.open', [$site->slug, $selectedEnvironment->slug])" target="_blank" rel="noopener">Open
                    {{ $environmentName }}</x-lifna::link>
                @if ($isProduction)
                    <x-lifna::link :href="route('sites.domains', $site->slug)">Connect your domain</x-lifna::link>
                @endif
            </div>
        </x-lifna::card>
        <x-lifna::card title="No SFTP or database login" :level="2">
            <p class="text-fg-muted">Lifna doesn’t offer either. DDEV sends both parts over an encrypted upload instead, so there is no server login to look
                after.</p>
        </x-lifna::card>
        <x-lifna::card title="What is sent" :level="2">
            <p class="text-fg-muted">The whole database and the public files folder. Private files and settings are not sent, so ask support if your site uses
                private files. Use <x-lifna::link :href="route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => $selectedEnvironment->slug])">Variables</x-lifna::link> for secrets.</p>
        </x-lifna::card>
    </aside>
</div>
