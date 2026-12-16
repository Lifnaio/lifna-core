<x-app-layout title="Resize {{ $server->name }}">
    <x-page-header title="Resize {{ $server->name }}"
        subtitle="Move this server to a bigger or smaller size. Its sites stay on it, with their files and databases." icon="lucide:scaling">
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
                <x-slot:subtitle>Prices are the server and its daily backups at cost, plus Lifna's management fee. Resizing restarts the server, so its sites
                    are offline for a few
                    minutes.</x-slot:subtitle>
                @if ($catalogueError)
                    <div class="p-5">
                        <x-alert tone="warning">{{ $catalogueError }}</x-alert>
                    </div>
                @else
                    <form method="POST" action="{{ route('servers.resize', $server) }}">
                        @csrf
                        <fieldset @disabled(!$server->canResize())>
                            <legend class="sr-only">Size</legend>
                            <ul class="divide-y divide-slate-100">
                                @foreach ($sizes as $size)
                                    @php($memory = rtrim(rtrim(number_format($size['memory_gb'], 1), '0'), '.'))
                                    <li>
                                        <label data-size-option="{{ $size['name'] }}"
                                            class="flex cursor-pointer items-center gap-4 px-5 py-3 transition-colors hover:bg-slate-50 has-[:checked]:bg-purple-50/60">
                                            <input type="radio" name="server_type" value="{{ $size['name'] }}" @checked($size['current'])
                                                class="h-4 w-4 border-slate-300 text-purple-700 focus:ring-purple-600">
                                            <span
                                                class="w-16 flex-shrink-0 whitespace-nowrap font-mono text-sm font-semibold text-slate-900">{{ $size['label'] }}</span>
                                            <span class="min-w-0 flex-1">
                                                <span class="grid grid-cols-3 gap-2 text-sm text-slate-700 sm:max-w-sm">
                                                    <span><strong class="font-semibold text-slate-900">{{ $size['cores'] }}</strong> vCPU</span>
                                                    <span><strong class="font-semibold text-slate-900">{{ $memory }}</strong> GB RAM</span>
                                                    <span><strong class="font-semibold text-slate-900">{{ $size['disk_gb'] }}</strong> GB disk</span>
                                                </span>
                                                <span class="mt-0.5 block text-xs text-slate-500">{{ $size['family'] }}</span>
                                            </span>
                                            <span class="text-right">
                                                <span
                                                    class="block text-sm font-semibold text-slate-900">£{{ number_format($size['price_pence'] / 100, 2) }}</span>
                                                <span class="block text-xs text-slate-500">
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
                                <p class="px-5 pt-3 text-sm text-red-700">{{ $message }}</p>
                            @enderror
                            <div class="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                                <p class="text-xs text-slate-500">The disk never shrinks, so smaller sizes need a disk at least as big as this server's.</p>
                                <x-button type="submit" icon="lucide:scaling" :disabled="!$server->canResize()">Resize server</x-button>
                            </div>
                        </fieldset>
                    </form>
                @endif
            </x-card>
        </div>

        <aside class="min-w-0 space-y-5">
            <x-card title="Last 24 hours">
                @if ($usage)
                    <dl class="space-y-2 text-sm">
                        @foreach ([['CPU', $usage['cpu_avg'], $usage['cpu_p95']], ['Memory', $usage['memory_avg'], $usage['memory_p95']]] as [$label, $avg, $peak])
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-slate-500">{{ $label }}</dt>
                                <dd class="text-right text-slate-900"><strong class="font-semibold">{{ $avg }}%</strong> average ·
                                    {{ $peak }}% busy</dd>
                            </div>
                        @endforeach
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">Disk</dt>
                            <dd class="text-right text-slate-900"><strong class="font-semibold">{{ $usage['disk_max'] }}%</strong> used</dd>
                        </div>
                    </dl>
                    <p class="mt-3 text-xs text-slate-500">"Busy" is the level use stays under 95% of the time.</p>
                    @if ($pressure)
                        <x-alert tone="warning" class="mt-3">This server needs more room: {{ $pressure }}.</x-alert>
                    @endif
                @else
                    <p class="text-sm text-slate-500">Lifna needs a couple of hours of readings from the server before it can show how busy it is.</p>
                @endif
            </x-card>

            <x-card title="Auto resize">
                <form method="POST" action="{{ route('servers.autoscale', $server) }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <label class="flex items-start gap-3">
                        <input type="hidden" name="autoscale_enabled" value="0">
                        <input type="checkbox" name="autoscale_enabled" value="1" @checked(old('autoscale_enabled', $server->autoscale_enabled))
                            class="mt-0.5 h-4 w-4 rounded border-slate-300 text-purple-700 focus:ring-purple-600">
                        <span class="text-sm text-slate-700">Move this server up one size when it's been short of memory or CPU for a day. Lifna emails you
                            when it does.</span>
                    </label>
                    <div>
                        <x-label for="autoscale_max_server_type">Never go above</x-label>
                        <select id="autoscale_max_server_type" name="autoscale_max_server_type" class="w-full rounded-lg border-slate-200 text-sm">
                            <option value="">No limit</option>
                            @foreach ($sizes as $size)
                                <option value="{{ $size['name'] }}" @selected(old('autoscale_max_server_type', $server->autoscale_max_server_type) === $size['name'])>
                                    {{ $size['label'] }} (£{{ number_format($size['price_pence'] / 100, 2) }} / month)</option>
                            @endforeach
                        </select>
                        @error('autoscale_max_server_type')
                            <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <x-label for="autoscale_window_hour">Resize window (UTC)</x-label>
                        <select id="autoscale_window_hour" name="autoscale_window_hour" class="w-full rounded-lg border-slate-200 text-sm">
                            @for ($hour = 0; $hour < 24; $hour++)
                                <option value="{{ $hour }}" @selected((int) old('autoscale_window_hour', $server->autoscale_window_hour) === $hour)>
                                    {{ sprintf('%02d:00 to %02d:00', $hour, ($hour + 1) % 24) }}</option>
                            @endfor
                        </select>
                        <p class="mt-1 text-xs text-slate-500">Sites are offline for a few minutes during a resize, so pick a quiet hour.</p>
                    </div>
                    <x-button type="submit" variant="secondary" class="w-full">Save auto resize</x-button>
                </form>
            </x-card>

            @if ($coverPricePence !== null)
                <x-card title="24/7 cover" data-cover>
                    <p class="text-sm text-slate-700">An engineer on call around the clock, and a 99.9% uptime guarantee for this server.</p>
                    <p class="mt-2 text-sm text-slate-500">
                        <strong class="font-semibold text-slate-900">£{{ number_format($coverPricePence / 100, 2) }}</strong> / month, charged for the days
                        it's on.
                    </p>
                    <form method="POST" action="{{ route('servers.cover', $server) }}" class="mt-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="cover_enabled" value="{{ $server->cover_enabled ? 0 : 1 }}">
                        @if ($server->cover_enabled)
                            <p class="mb-3"><x-badge tone="success">On</x-badge></p>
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
            setTimeout(() => window.location.reload(), 15000);
        </script>
    @endif
</x-app-layout>
