@php
    /**
     * @var \App\Models\Site $site
     * @var string $serviceRange
     * @var list<array{server: \App\Models\Server, rows: list<array<string, mixed>>, labels: list<string>, series: list<array{name: string, cpu: list<float|null>, memory: list<float|null>}>}> $services
     */
    $serviceRangeLabel = 'last ' . \App\Services\ServiceUsageService::RANGES[$serviceRange]['label'];
    $percent = fn(int|float $value): string => ($value > 0 && $value < 0.1 ? '<0.1' : number_format($value, 1)) . '%';
    $tones = ['Web server' => 'ink', 'MariaDB' => 'accent', 'Valkey' => 'grey', 'Meilisearch' => 'info', 'RabbitMQ' => 'warning'];
    $lines = fn(array $series, string $key): array => array_map(
        fn(array $line): array => ['label' => $line['name'], 'values' => $line[$key], 'tone' => $tones[$line['name']]],
        $series,
    );
    // Lifna's own servers aren't the customer's to see, so they go unnamed here as on the rest of the page.
    $serverName = fn(\App\Models\Server $server, int $number): string => auth()->user() && $server->isVisibleTo(auth()->user())
        ? $server->name
        : 'Server ' . $number;
@endphp
<section id="services" class="scroll-mt-6 space-y-4" aria-labelledby="usage-services-h" data-usage-services>
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0">
            <h2 id="usage-services-h" class="text-base font-semibold text-fg">Services</h2>
            <p class="text-sm text-fg-muted">CPU and memory each part of {{ $site->name }} uses, measured every five minutes.</p>
        </div>
        @if ($services !== [])
            <div class="flex gap-1" role="group" aria-label="Services range">
                @foreach (\App\Services\ServiceUsageService::RANGES as $key => $window)
                    <x-lifna::button size="sm" :variant="$key === $serviceRange ? 'secondary' : 'ghost'" :href="route('sites.usage', ['slug' => $site->slug, 'days' => $report['days'], 'services' => $key]) . '#services'"
                        aria-current="{{ $key === $serviceRange ? 'true' : 'false' }}">{{ $key }}</x-lifna::button>
                @endforeach
            </div>
        @endif
    </div>

    @forelse ($services as $group)
        @if (count($services) > 1)
            <h3 class="text-sm font-medium text-fg">{{ $serverName($group['server'], $loop->iteration) }}</h3>
        @endif
        <x-lifna::table :caption="'Services' . (count($services) > 1 ? ' on ' . $serverName($group['server'], $loop->iteration) : '') . ', ' . $serviceRangeLabel" data-usage-services-table>
            <thead>
                <tr class="border-b border-line text-left text-xs text-fg-muted">
                    <th scope="col" class="px-4 py-2 font-medium">Service</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">CPU now</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">CPU average</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">CPU peak</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">Memory now</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">Memory peak</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($group['rows'] as $row)
                    <tr data-service-usage="{{ $row['service'] }}">
                        <th scope="row" class="py-2.5 text-left font-normal sm:px-4">
                            <span class="font-medium text-fg">{{ $row['name'] }}</span>
                            <span class="block text-xs text-fg-muted">{{ $row['environment'] ?? $row['note'] . ', shared by every environment' }}</span>
                        </th>
                        <td class="px-4 py-2.5 text-right tabular-nums text-fg" data-label="CPU now">
                            {{ $row['current'] ? $percent($row['cpu']) : 'No reading' }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums text-fg-muted" data-label="CPU average">{{ $percent($row['cpu_average']) }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums text-fg-muted" data-label="CPU peak">{{ $percent($row['cpu_max']) }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums text-fg" data-label="Memory now">
                            @if ($row['current'])
                                {{ $size($row['memory']) }}@if ($row['memory_limit'] > 0)
                                    <span class="text-fg-muted"> of {{ $size($row['memory_limit']) }}</span>
                                @endif
                            @else
                                No reading
                            @endif
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums text-fg-muted" data-label="Memory peak">{{ $size($row['memory_max']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <div class="grid gap-4 lg:grid-cols-2">
            <x-lifna::chart title="Memory by service" :level="3" height="h-32" :axis="true" missing="No reading" data-usage-chart="service-memory"
                :labels="$group['labels']" :format="$size" :series="$lines($group['series'], 'memory')" :description="'Average memory, ' . $serviceRangeLabel . '.'" />
            <x-lifna::chart title="CPU by service" :level="3" height="h-32" :axis="true" missing="No reading" data-usage-chart="service-cpu"
                :labels="$group['labels']" :format="$percent" :series="$lines($group['series'], 'cpu')" :description="'Average share of the server’s CPU, ' . $serviceRangeLabel . '.'" />
        </div>
        @empty
            <x-lifna::empty-state :level="3" icon="lucide:activity" title="No readings yet"
                description="Readings start within ten minutes of the site’s server moving to the latest Lifna agent, which happens by itself."
                class="rounded-card border border-line bg-surface" data-usage-services-empty />
        @endforelse
        @if ($services !== [])
            <p class="text-xs text-fg-muted">CPU is a share of the whole server. The graphs add a service’s environments together. Memory leaves out file cache the
                server can take back at any time.</p>
        @endif
    </section>
