<x-app-layout title="Resize {{ $server->name }}">
    <x-page-header title="Resize {{ $server->name }}"
        subtitle="Move this server to a bigger or smaller size. Its sites stay on it, with their files and databases.">
        <x-slot:actions>
            <x-button :href="route('servers.index')" variant="secondary" icon="lucide:arrow-left">Your servers</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($server->isResizing())
        <x-alert tone="info" title="Resizing to {{ $server->resizing_to }}" class="mb-4" data-resizing>
            Started {{ $server->resize_started_at?->diffForHumans() }}. The server shuts down, changes size and starts again, which usually takes a few
            minutes. Its sites are offline until it's back.
        </x-alert>
    @elseif ($server->resize_error)
        <x-alert tone="danger" title="The last resize didn't go through" class="mb-4">
            {{ $server->resize_error }} The server is still {{ $server->provider_server_type }}.
        </x-alert>
    @endif

    <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div class="min-w-0 space-y-5">
            <x-card title="Size" padding="p-0">
                <x-slot:subtitle>Prices are the server and its daily backups at
                    cost{{ $chargesManagement ? ', plus the Lifna fee' : ', with no fee added' }}. Resizing restarts the server, so its
                    sites are offline for a few minutes.</x-slot:subtitle>
                @if ($catalogueError)
                    <div class="p-5">
                        <x-alert tone="warning">{{ $catalogueError }}</x-alert>
                    </div>
                @else
                    <p class="border-b border-line px-5 pb-4 text-sm text-fg-muted" data-size-note>
                        {{ $growsDisk ? 'Going up can grow the disk. When it does, the server can\'t come back to a smaller size.' : 'Going up never grows the disk, so you can come back to today\'s size whenever you like.' }}
                        Sizes with a smaller disk than this server's aren't listed, because a disk can't shrink. To use one, add
                        a
                        new server and move the sites to it.</p>
                    <form method="POST" action="{{ route('servers.resize', $server) }}">
                        @csrf
                        <fieldset @disabled(!$server->canResize())>
                            <legend class="sr-only">Size</legend>
                            <ul class="divide-y divide-line">
                                @foreach ($sizes as $size)
                                    @php($memory = rtrim(rtrim(number_format($size['memory_gb'], 1), '0'), '.'))
                                    <li>
                                        <label data-size-option="{{ $size['name'] }}"
                                            class="flex cursor-pointer items-center gap-4 px-5 py-3 transition-colors hover:bg-subtle has-[:checked]:bg-accent-soft/60">
                                            <input type="radio" name="server_type" value="{{ $size['name'] }}" @checked($size['current'])
                                                class="h-4 w-4 border-line-control text-accent-fg focus:ring-accent">
                                            <span
                                                class="w-16 flex-shrink-0 whitespace-nowrap font-mono text-sm font-semibold text-fg">{{ $size['label'] }}</span>
                                            <span class="min-w-0 flex-1">
                                                <span class="grid grid-cols-3 gap-2 text-sm text-fg-muted sm:max-w-sm">
                                                    <span><strong class="font-semibold text-fg">{{ $size['cores'] }}</strong> vCPU</span>
                                                    <span><strong class="font-semibold text-fg">{{ $memory }}</strong> GB RAM</span>
                                                    <span><strong class="font-semibold text-fg">{{ $size['disk_gb'] }}</strong> GB disk</span>
                                                </span>
                                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $size['family'] }}</span>
                                            </span>
                                            <span class="text-right">
                                                <span class="block text-sm font-semibold text-fg">£{{ number_format($size['price_pence'] / 100, 2) }}</span>
                                                <span class="block text-xs text-fg-muted">
                                                    @if ($size['current'])
                                                        <x-badge tone="purple">Current</x-badge>
                                                    @else
                                                        per month
                                                    @endif
                                                </span>
                                            </span>
                                        </label>
                                    </li>
                                @endforeach
                            </ul>
                            @error('server_type')
                                <p class="px-5 pt-3 text-sm text-danger-fg">{{ $message }}</p>
                            @enderror
                            <div class="flex flex-col gap-3 border-t border-line px-5 py-4 sm:flex-row sm:items-center sm:justify-end">
                                <x-button type="submit" icon="lucide:scaling" :disabled="!$server->canResize()">Resize server</x-button>
                            </div>
                        </fieldset>
                    </form>
                @endif
            </x-card>

            @if (!$catalogueError)
                @include('servers._size-schedules')
            @endif
        </div>

        <aside class="min-w-0 space-y-5">
            <x-card title="Last 24 hours">
                @if ($usage)
                    <dl class="space-y-2 text-sm">
                        @foreach ([['CPU', $usage['cpu_avg'], $usage['cpu_p95']], ['Memory', $usage['memory_avg'], $usage['memory_p95']]] as [$label, $avg, $peak])
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-fg-muted">{{ $label }}</dt>
                                <dd class="text-right text-fg"><strong class="font-semibold">{{ $avg }}%</strong> average ·
                                    {{ $peak }}% busy</dd>
                            </div>
                        @endforeach
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-fg-muted">Disk</dt>
                            <dd class="text-right text-fg"><strong class="font-semibold">{{ $usage['disk_max'] }}%</strong> used</dd>
                        </div>
                    </dl>
                    <p class="mt-3 text-xs text-fg-muted">"Busy" is the level use stays under 95% of the time.</p>
                    @if ($pressure)
                        <x-alert tone="warning" class="mt-3">This server needs more room: {{ $pressure }}.</x-alert>
                    @endif
                @else
                    <p class="text-sm text-fg-muted">Lifna needs a couple of hours of readings from the server before it can show how busy it is.</p>
                @endif
            </x-card>

            <x-card title="Auto resize">
                <form method="POST" action="{{ route('servers.autoscale', $server) }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <label class="flex items-start gap-3">
                        <input type="hidden" name="autoscale_enabled" value="0">
                        <input type="checkbox" name="autoscale_enabled" value="1" @checked(old('autoscale_enabled', $server->autoscale_enabled))
                            class="mt-0.5 h-4 w-4 rounded border-line-control text-accent-fg focus:ring-accent">
                        <span class="text-sm text-fg-muted">Move this server up one size when it's been short of memory or CPU for a day. Lifna emails you
                            when it does.</span>
                    </label>
                    <div>
                        <x-label for="autoscale_max_server_type">Never go above</x-label>
                        <x-lifna::select id="autoscale_max_server_type" name="autoscale_max_server_type">
                            <option value="">No limit</option>
                            @foreach ($sizes as $size)
                                <option value="{{ $size['name'] }}" @selected(old('autoscale_max_server_type', $server->autoscale_max_server_type) === $size['name'])>
                                    {{ $size['label'] }} (£{{ number_format($size['price_pence'] / 100, 2) }} / month)</option>
                            @endforeach
                        </x-lifna::select>
                        @error('autoscale_max_server_type')
                            <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <x-label for="autoscale_window_hour">Resize window (UTC)</x-label>
                        <x-lifna::select id="autoscale_window_hour" name="autoscale_window_hour">
                            @for ($hour = 0; $hour < 24; $hour++)
                                <option value="{{ $hour }}" @selected((int) old('autoscale_window_hour', $server->autoscale_window_hour) === $hour)>
                                    {{ sprintf('%02d:00 to %02d:00', $hour, ($hour + 1) % 24) }}</option>
                            @endfor
                        </x-lifna::select>
                        <p class="mt-1 text-xs text-fg-muted">Sites are offline for a few minutes during a resize, so pick a quiet hour.</p>
                    </div>
                    <x-button type="submit" variant="secondary" class="w-full">Save auto resize</x-button>
                </form>
            </x-card>

            @if ($coverPricePence !== null)
                <x-card title="24/7 cover" data-cover>
                    @if ($coverOffered)
                        <p class="text-sm text-fg-muted">An engineer on call around the clock, and a 99.9% uptime guarantee for this server.</p>
                        <p class="mt-2 text-sm text-fg-muted">
                            <strong class="font-semibold text-fg">£{{ number_format($coverPricePence / 100, 2) }}</strong> / month, charged for the
                            days it's on.
                        </p>
                    @else
                        <p class="text-sm text-fg-muted">Lifna no longer offers 24/7 cover. There is no engineer on call and no uptime guarantee for this
                            server, and it won't be on your next invoice. Your sites aren't affected.</p>
                    @endif
                    <form method="POST" action="{{ route('servers.cover', $server) }}" class="mt-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="cover_enabled" value="{{ $server->cover_enabled ? 0 : 1 }}">
                        @if ($server->cover_enabled)
                            @if ($coverOffered)
                                <p class="mb-3"><x-badge tone="success">On</x-badge></p>
                            @endif
                            <x-button type="submit" variant="secondary" class="w-full">Turn off 24/7 cover</x-button>
                        @else
                            <x-button type="submit" class="w-full" icon="lucide:shield-check">Turn on 24/7 cover</x-button>
                        @endif
                    </form>
                </x-card>
            @endif
        </aside>
    </div>

    @if ($server->isResizing())
        <script>
            window.lifnaWhenAwake(() => window.location.reload(), 15000);
        </script>
    @endif
</x-app-layout>
