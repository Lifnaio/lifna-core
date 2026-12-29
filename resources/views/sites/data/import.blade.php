{{--
    Bringing an existing site's database and files here. The code comes from Git, so this is the other half of a move,
    and it works on every environment. It uses the project connected on the DDEV tab, and each step reads what has
    been done already.
--}}
@php
    $isProduction = $selectedEnvironment->isProduction();
    $last = $import['last'];
    $running = in_array($last?->status, ['pending', 'running'], true);
    [$lastTone, $lastTitle] = match (true) {
        $running => ['info', 'An upload to ' . $environmentName . ' is under way'],
        $last?->status === 'success' => ['success', $environmentName . ' has your database and files'],
        default => ['danger', 'The last upload to ' . $environmentName . ' did not finish'],
    };
    $sent = $last?->status === 'success';
    $verified = $connection?->connectionState() === \App\Enums\LocalConnectionState::Verified;
    $loadCommands = "ddev import-db --file=database.sql.gz\nddev import-files --source=files.tar.gz";
    $steps = [
        ['project', 'Prepare the project on your computer', $verified],
        ['load', 'Load your current site into it', $sent],
        ['token', 'Connect the project to ' . $environmentName, $import['connected']],
        ...$isProduction ? [['allow', 'Open Production for uploads', $selectedEnvironment->acceptsDataUploads()]] : [],
        ['send', 'Push the database and files', $sent],
        ['check', 'Check the site', false],
    ];
@endphp
<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]" data-data-panel="import" data-import-target="{{ $selectedEnvironment->slug }}">
    <div class="min-w-0 space-y-6">
        @includeWhen($newToken, 'sites.data.new-token')

        @if ($last && !$newToken)
            <x-lifna::alert :tone="$lastTone" :title="$lastTitle" data-last-upload="{{ $last->status }}">
                {{ $last->message }}
                <x-lifna::link :href="route('actions.show', [$site->slug, $last->id])">See the details</x-lifna::link>
            </x-lifna::alert>
        @endif

        <x-lifna::card :title="'Bring a database and files to ' . $environmentName" :level="2"
            subtitle="Your code comes from Git. The database and public files come from your own computer, with DDEV.">
            <ol class="space-y-6 text-sm" data-import-steps>
                @foreach ($steps as [$key, $title, $done])
                    <li class="flex gap-3" data-import-step="{{ $key }}" data-state="{{ $done ? 'done' : 'todo' }}">
                        @include('sites.data.step', ['number' => $loop->iteration])
                        <div class="min-w-0 flex-1">
                            <h3 class="font-medium text-fg">{{ $title }}@if ($done)
                                    <span class="sr-only"> (done)</span>
                                @endif
                            </h3>
                            @includeUnless($done && in_array($key, ['project', 'load'], true), 'sites.data.import-' . $key)
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-lifna::card>
    </div>

    <aside class="min-w-0 space-y-6" aria-label="About bringing data in">
        @if (!$isProduction)
            <x-lifna::card title="Production is not touched" :level="2">
                <p class="text-fg-muted">Only {{ $environmentName }} changes. Its address may show errors while the data is replaced.</p>
            </x-lifna::card>
        @elseif (!$import['servesVisitors'])
            <x-lifna::card title="Your current site stays as it is" :level="2" data-moving-in>
                <p class="text-fg-muted">Visitors keep seeing the old one until you change your domain’s DNS record.</p>
            </x-lifna::card>
        @endif
        <x-lifna::card title="What is sent" :level="2">
            <p class="text-fg-muted">The whole database and the public files folder. Private files and settings are not sent, so ask support if your site uses
                private files. Use <x-lifna::link :href="route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => $selectedEnvironment->slug])">Variables</x-lifna::link> for secrets.</p>
        </x-lifna::card>
        <x-lifna::card title="No SFTP or database login" :level="2">
            <p class="text-fg-muted">Lifna doesn’t offer either. DDEV sends both parts over an encrypted upload instead, so there is no server login to look
                after.</p>
        </x-lifna::card>
    </aside>
</div>
