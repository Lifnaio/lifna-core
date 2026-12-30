@php
    $zone = old('timezone', 'UTC');
    $current = collect($sizes)->firstWhere('current', true);
@endphp
<x-card title="Bigger size for a busy day" id="busy-days" data-busy-days
    subtitle="Got a release or a sale coming? Set when the server goes up a size and when it comes back down.">
    @error('schedule')
        <x-alert tone="danger" class="mb-4">{{ $message }}</x-alert>
    @enderror

    @if ($schedules->isNotEmpty())
        <ul class="mb-5 divide-y divide-line rounded-control border border-line" data-size-schedules>
            @foreach ($schedules as $schedule)
                @php
                    $when =
                        "Up {$schedule->startsLabel()}, down {$schedule->endsLabel()} ({$schedule->zoneLabel()})" .
                        ($schedule->extra_pence > 0 ? '. About £' . number_format($schedule->extra_pence / 100, 2) . ' extra.' : '.');
                    $isUp = $schedule->status === \App\Enums\SizeScheduleStatus::Up;
                    $isPlanned = $schedule->status === \App\Enums\SizeScheduleStatus::Scheduled;
                @endphp
                <li class="space-y-2 px-4 py-3" data-size-schedule="{{ $schedule->id }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono text-sm font-semibold text-fg">{{ $schedule->from_server_type }} → {{ $schedule->to_server_type }}</span>
                        <x-badge :tone="$schedule->status->tone()">{{ $schedule->status->label() }}</x-badge>
                    </div>
                    <p class="text-sm text-fg-muted">{{ $when }}</p>
                    @if ($schedule->note)
                        <p class="text-sm text-fg-muted">{{ $schedule->note }}</p>
                    @endif
                    @if ($isUp || $isPlanned)
                        <div class="flex flex-wrap gap-2">
                            @if ($isUp && $schedule->ends_at->isFuture())
                                <x-button type="button" size="sm" variant="secondary"
                                    data-lifna-open="size-schedule-down-{{ $schedule->id }}">{{ 'Bring it down now' }}</x-button>
                            @endif
                            <x-button type="button" size="sm" variant="secondary"
                                data-lifna-open="size-schedule-cancel-{{ $schedule->id }}">{{ $isUp ? 'Keep this size' : 'Cancel' }}</x-button>
                        </div>
                        @if ($isUp)
                            <x-confirm-modal id="size-schedule-down-{{ $schedule->id }}" title="Go back to {{ $schedule->from_server_type }} now?"
                                message="Its sites are offline for a few minutes while the server restarts." confirmLabel="Bring it down" confirmTone="warning"
                                :action="route('servers.size-schedules.come-down', [$server, $schedule])" />
                        @endif
                        <x-confirm-modal id="size-schedule-cancel-{{ $schedule->id }}"
                            title="{{ $isUp ? 'Keep ' . $schedule->to_server_type . '?' : 'Cancel this?' }}"
                            message="{{ $isUp ? 'The server won\'t come back down by itself, and you keep paying for the bigger size.' : 'The server keeps its usual size.' }}"
                            confirmLabel="{{ $isUp ? 'Keep this size' : 'Yes, cancel it' }}" cancelLabel="Go back" confirmTone="warning" method="DELETE"
                            :action="route('servers.size-schedules.destroy', [$server, $schedule])" />
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($biggerSizes === [])
        <p class="text-sm text-fg-muted" data-no-bigger-size>
            {{ $current === null ? 'This server\'s size is no longer sold, so it couldn\'t come back to it. Resize it to one of the sizes above first.' : ($growsDisk ? 'The bigger sizes here grow the disk, so the server couldn\'t come back down afterwards. You can still resize it above.' : 'This server is already the biggest size it can be.') }}
        </p>
    @else
        <form method="POST" action="{{ route('servers.size-schedules.store', $server) }}" class="space-y-4"
            data-quote-url="{{ route('servers.size-schedules.quote', $server) }}" data-size-schedule-form>
            @csrf
            <div>
                <x-label for="schedule_size">Go up to</x-label>
                <x-lifna::select id="schedule_size" name="size" :error="$errors->first('size')">
                    @foreach ($biggerSizes as $size)
                        <option value="{{ $size['name'] }}" @selected(old('size') === $size['name'])>
                            {{ $size['label'] }}: {{ $size['cores'] }} vCPU, {{ (float) $size['memory_gb'] }} GB RAM
                            (£{{ number_format($size['price_pence'] / 100, 2) }} /
                            month)
                        </option>
                    @endforeach
                </x-lifna::select>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-label for="schedule_starts_at">Goes up at</x-label>
                    <x-lifna::input id="schedule_starts_at" name="starts_at" type="datetime-local" :value="old('starts_at')"
                        hint="Leave empty to go up now. Before a release, allow a couple of hours in case it has to wait." :error="$errors->first('starts_at')" />
                </div>
                <div>
                    <x-label for="schedule_ends_at">Comes back down at</x-label>
                    <x-lifna::input id="schedule_ends_at" name="ends_at" type="datetime-local" required :value="old('ends_at')"
                        hint="Pick a quiet time, such as early the next morning." :error="$errors->first('ends_at')" />
                </div>
            </div>
            <div class="sm:w-80">
                <x-label for="schedule_timezone">Time zone</x-label>
                <x-lifna::select id="schedule_timezone" name="timezone" :error="$errors->first('timezone')" :data-detect="old('timezone') === null ? '1' : null">
                    @foreach (\DateTimeZone::listIdentifiers() as $identifier)
                        <option value="{{ $identifier }}" @selected($zone === $identifier)>{{ str_replace('_', ' ', $identifier) }}</option>
                    @endforeach
                </x-lifna::select>
            </div>
            <x-alert tone="warning" :live="false">
                Every site on this server is offline for a few minutes twice: once when it goes up and once when it comes back down.
                @if ($startsBilling)
                    This server isn't on your invoice today. Going up puts it there, and it stays there after it comes back down.
                @endif
            </x-alert>
            <p class="text-sm font-medium text-fg" role="status" aria-live="polite" data-size-schedule-quote></p>
            <div class="flex justify-end">
                <x-button type="submit" icon="lucide:calendar-clock">Set these times</x-button>
            </div>
        </form>
        <script>
            (() => {
                const form = document.querySelector('[data-size-schedule-form]');
                const zone = form.elements.timezone;
                const quote = form.querySelector('[data-size-schedule-quote]');
                let pending;
                let latest = 0;
                if (zone.dataset.detect) {
                    const mine = Intl.DateTimeFormat().resolvedOptions().timeZone;
                    if ([...zone.options].some((option) => option.value === mine)) zone.value = mine;
                }
                const refresh = () => {
                    clearTimeout(pending);
                    const asked = ++latest;
                    if (!form.elements.ends_at.value) {
                        quote.textContent = '';
                        return;
                    }
                    pending = setTimeout(async () => {
                        const url = new URL(form.dataset.quoteUrl, window.location.origin);
                        ['size', 'starts_at', 'ends_at', 'timezone'].forEach((name) => url.searchParams.set(name, form.elements[name].value));
                        let message;
                        try {
                            message = (await (await fetch(url, {
                                headers: {
                                    Accept: 'application/json'
                                }
                            })).json()).message;
                        } catch {
                            message = 'The extra cost could not be worked out just now.';
                        }
                        if (asked === latest) quote.textContent = message ?? '';
                    }, 300);
                };
                form.addEventListener('input', refresh);
                refresh();
            })();
        </script>
    @endif
</x-card>
