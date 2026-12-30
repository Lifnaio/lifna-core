<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Enums\SizeScheduleStatus;
use App\Models\Action;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\ServerSizeSchedule;
use App\Models\User;
use App\Notifications\ServerSizeScheduleNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Takes a server up to a bigger size for a busy spell and back down afterwards, at times the customer
 * sets. The scheduler calls run() every minute; the resizes themselves go through ServerResizeService.
 */
class ServerSizeScheduleService
{
    // Each move takes the sites offline for minutes, so a shorter spell would mostly be downtime.
    public const int MIN_MINUTES = 60;

    public const int MAX_DAYS = 60;

    // A backup or deploy usually ends well inside this, so only a longer wait is worth an email.
    private const int QUIET_WAIT_MINUTES = 30;

    public function __construct(
        private readonly ServerResizeService $resizes,
        private readonly ServerCatalogue $catalogue,
    ) {}

    /**
     * The sizes it makes sense to go up to: at least as many cores and as much memory as now, and dearer.
     * One that grows the disk is left out, and it is empty when the current size is no longer sold, because the server could never come back to it.
     *
     * @param  list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, price_pence: int, current: bool, grows_disk?: bool}>  $sizes
     * @return list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, price_pence: int, current: bool, grows_disk?: bool}>
     */
    public function biggerSizes(array $sizes): array
    {
        $current = collect($sizes)->firstWhere('current', true);
        if ($current === null) {
            return [];
        }

        return array_values(array_filter($sizes, fn (array $size): bool => $size['price_pence'] > $current['price_pence']
            && $size['cores'] >= $current['cores'] && $size['memory_gb'] >= $current['memory_gb'] && ! ($size['grows_disk'] ?? false)));
    }

    /**
     * What the spell adds to the bill, counted the way invoices count it: whole days (UTC), each charged
     * at the size the server ends that day on.
     *
     * @return array{days: int, extra_pence: int}
     *
     * @throws ServerProviderException
     */
    public function quote(Server $server, string $serverType, CarbonInterface $startsAt, CarbonInterface $endsAt): array
    {
        $sizes = $this->resizes->sizes($server);
        $target = collect($this->biggerSizes($sizes))->firstWhere('name', $serverType);
        $current = collect($sizes)->firstWhere('current', true);
        if ($target === null || $current === null) {
            throw new ServerProviderException('Pick one of the bigger sizes listed.');
        }

        $day = $startsAt->toImmutable()->utc()->startOfDay();
        $until = $endsAt->toImmutable()->utc()->startOfDay();
        $days = 0;
        $extra = 0.0;
        for (; $day->lt($until); $day = $day->addDay()) {
            $days++;
            $extra += ($target['price_pence'] - $current['price_pence']) / $day->daysInMonth;
        }

        return ['days' => $days, 'extra_pence' => (int) round($extra)];
    }

    /**
     * @throws ServerProviderException
     */
    public function plan(Server $server, User $user, string $serverType, CarbonInterface $startsAt, CarbonInterface $endsAt, string $timezone): ServerSizeSchedule
    {
        $quote = $this->quote($server, $serverType, $startsAt, $endsAt);

        return DB::transaction(function () use ($server, $user, $serverType, $startsAt, $endsAt, $timezone, $quote): ServerSizeSchedule {
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            // An hour's gap leaves time to come down from one spell before going up for the next.
            $clash = $server->sizeSchedules()->open()
                ->where('starts_at', '<', $endsAt->toImmutable()->addMinutes(self::MIN_MINUTES))
                ->where('ends_at', '>', $startsAt->toImmutable()->subMinutes(self::MIN_MINUTES))
                ->first();
            if ($clash instanceof ServerSizeSchedule) {
                throw new ServerProviderException("This overlaps the bigger size already planned from {$clash->startsLabel()} to {$clash->endsLabel()} ({$clash->zoneLabel()}). Leave at least an hour between them.");
            }

            return $server->sizeSchedules()->create([
                'user_id' => $user->id,
                'to_server_type' => $serverType,
                'from_server_type' => (string) $server->provider_server_type,
                'starts_at' => $startsAt->toImmutable()->utc(),
                'ends_at' => $endsAt->toImmutable()->utc(),
                'timezone' => $timezone,
                'extra_pence' => $quote['extra_pence'],
                'status' => SizeScheduleStatus::Scheduled,
            ]);
        });
    }

    /** Before it has gone up this cancels it. While it is up it means "stay on this size". */
    public function cancel(ServerSizeSchedule $schedule): bool
    {
        if ($schedule->claim(SizeScheduleStatus::Scheduled, SizeScheduleStatus::Cancelled)) {
            return true;
        }

        return $schedule->claim(SizeScheduleStatus::Up, SizeScheduleStatus::Cancelled);
    }

    /** The next run, within a minute, takes the server back down. */
    public function comeDownNow(ServerSizeSchedule $schedule): bool
    {
        return ServerSizeSchedule::query()->whereKey($schedule->id)->where('status', SizeScheduleStatus::Up)
            ->where('ends_at', '>', now())->update(['ends_at' => now()]) === 1;
    }

    public function run(): void
    {
        foreach (ServerSizeSchedule::query()->open()->with(['server', 'user'])->orderBy('starts_at')->get() as $schedule) {
            try {
                $this->advance($schedule);
            } catch (\Throwable $e) {
                // One server's trouble must not hold up another customer's busy day.
                report($e);
            }
        }
    }

    private function advance(ServerSizeSchedule $schedule): void
    {
        $server = $schedule->server;
        if ($server->isRevoked()) {
            $schedule->update(['status' => SizeScheduleStatus::Cancelled, 'note' => 'The server was removed.']);

            return;
        }

        match ($schedule->status) {
            SizeScheduleStatus::Scheduled => $this->whenPlanned($schedule, $server),
            SizeScheduleStatus::GoingUp => $this->settleUp($schedule, $server),
            SizeScheduleStatus::Up => $this->whenUp($schedule, $server),
            SizeScheduleStatus::GoingDown => $this->settleDown($schedule, $server),
            default => null,
        };
    }

    private function whenPlanned(ServerSizeSchedule $schedule, Server $server): void
    {
        if ($schedule->starts_at->isFuture()) {
            $this->warnAhead($schedule, $server);

            return;
        }
        if ($schedule->ends_at->isPast()) {
            $this->failUp($schedule, $schedule->note ?? 'Lifna couldn\'t start the move before it was due to end.');

            return;
        }
        if (ServerSizeSchedule::query()->underWay()->where('server_id', $server->id)->whereKeyNot($schedule->id)->exists()) {
            $this->wait($schedule, 'The server is still finishing the spell before this one.');

            return;
        }

        try {
            $sizes = $this->resizes->sizes($server);
        } catch (ServerProviderException $e) {
            $this->wait($schedule, $e->getMessage(), notifyNow: true);

            return;
        }
        // Auto resize or a resize by hand may have changed the server since the times were set.
        if (collect($this->biggerSizes($sizes))->firstWhere('name', $schedule->to_server_type) === null) {
            $this->failUp($schedule, "{$schedule->to_server_type} is no longer a step up from {$server->provider_server_type} that the server can come back from.");

            return;
        }
        if (! $this->clearToMove($schedule, $server, $schedule->to_server_type)) {
            return;
        }

        if ($schedule->claim(SizeScheduleStatus::Scheduled, SizeScheduleStatus::GoingUp)) {
            $schedule->update(['from_server_type' => (string) $server->provider_server_type]);
            $this->move($schedule, $server, $schedule->to_server_type, SizeScheduleStatus::Scheduled);
        }
    }

    private function settleUp(ServerSizeSchedule $schedule, Server $server): void
    {
        if ($server->isResizing()) {
            return;
        }
        if ($server->provider_server_type !== $schedule->to_server_type) {
            // Not tried again by itself: this attempt already took the sites offline once.
            $this->failUp($schedule, $server->resize_error ?? 'The provider didn\'t change the size.');

            return;
        }
        $schedule->update(['status' => SizeScheduleStatus::Up, 'note' => null, 'delay_notified_at' => null]);
        $this->notify($schedule, ServerSizeScheduleNotification::WENT_UP);
    }

    private function whenUp(ServerSizeSchedule $schedule, Server $server): void
    {
        if ($server->isResizing()) {
            return;
        }
        if ($server->provider_server_type !== $schedule->to_server_type) {
            $schedule->update(['status' => SizeScheduleStatus::Cancelled, 'note' => 'The size was changed by hand, so Lifna left it alone.']);

            return;
        }
        if ($schedule->ends_at->isFuture() || ! $this->clearToMove($schedule, $server, $schedule->from_server_type)) {
            return;
        }
        if ($schedule->claim(SizeScheduleStatus::Up, SizeScheduleStatus::GoingDown)) {
            $this->move($schedule, $server, $schedule->from_server_type, SizeScheduleStatus::Up);
        }
    }

    private function settleDown(ServerSizeSchedule $schedule, Server $server): void
    {
        if ($server->isResizing()) {
            return;
        }
        if ($server->provider_server_type !== $schedule->from_server_type) {
            $schedule->update(['status' => SizeScheduleStatus::StuckUp, 'note' => $this->clip($server->resize_error ?? 'The provider didn\'t change the size.')]);
            $this->notify($schedule, ServerSizeScheduleNotification::STUCK_UP);

            return;
        }
        $schedule->update(['status' => SizeScheduleStatus::Finished, 'note' => null]);
        $this->notify($schedule, ServerSizeScheduleNotification::CAME_DOWN);
    }

    private function move(ServerSizeSchedule $schedule, Server $server, string $serverType, SizeScheduleStatus $before): void
    {
        try {
            $this->resizes->request($server, $serverType);
        } catch (ServerProviderException $e) {
            $schedule->update(['status' => $before]);
            $this->wait($schedule, $e->getMessage(), notifyNow: true);
        }
    }

    /** Everything that can be checked while the sites are still online, so a move that can't work never restarts the server. */
    private function clearToMove(ServerSizeSchedule $schedule, Server $server, string $serverType): bool
    {
        if (! $server->canResize()) {
            $this->wait($schedule, $server->isResizing() ? 'The server is already being resized.' : 'Lifna can\'t reach the server.', notifyNow: ! $server->isResizing());

            return false;
        }
        if ($this->isBusy($server)) {
            $this->wait($schedule, 'A deploy, backup or other job is still running on the server.');

            return false;
        }
        try {
            $available = $this->catalogue->driver($server->provider)->sizeAvailable($serverType, (string) $server->provider_location);
        } catch (\Throwable $e) {
            Log::warning('Could not check server size availability', ['server' => $server->slug, 'to' => $serverType, 'error' => $e->getMessage()]);
            $this->wait($schedule, "{$server->providerLabel()} isn't answering.", notifyNow: true);

            return false;
        }
        if ($available === false) {
            $this->wait($schedule, "{$server->providerLabel()} has no {$serverType} servers free in {$server->provider_location} right now.", notifyNow: true);

            return false;
        }

        return true;
    }

    /** A restart would cut off a backup halfway or fail a deploy. */
    private function isBusy(Server $server): bool
    {
        if (PodJob::query()->where('server_id', $server->id)->whereIn('status', PodJob::ACTIVE)->exists()) {
            return true;
        }

        return Action::query()->whereIn('environment_id', $server->environments()->select('id'))->where('status', 'running')->exists();
    }

    private function wait(ServerSizeSchedule $schedule, string $reason, bool $notifyNow = false): void
    {
        $due = $schedule->status === SizeScheduleStatus::Up ? $schedule->ends_at : $schedule->starts_at;
        $tell = $schedule->delay_notified_at === null && ($notifyNow || $due->lte(now()->subMinutes(self::QUIET_WAIT_MINUTES)));
        $schedule->update(['note' => $this->clip($reason), 'delay_notified_at' => $tell ? now() : $schedule->delay_notified_at]);
        if ($tell) {
            $this->notify($schedule, ServerSizeScheduleNotification::DELAYED);
        }
    }

    /** From a day before, looks hourly at whether the provider has the size, while there is still time to pick another. */
    private function warnAhead(ServerSizeSchedule $schedule, Server $server): void
    {
        if ($schedule->warned_at !== null || $schedule->starts_at->gt(now()->addDay()) || ! Cache::add("size-schedule-check:{$schedule->id}", true, now()->addHour())) {
            return;
        }
        if ($this->catalogue->driver($server->provider)->sizeAvailable($schedule->to_server_type, (string) $server->provider_location) === false) {
            $schedule->update(['warned_at' => now()]);
            $this->notify($schedule, ServerSizeScheduleNotification::MAY_NOT_GO_UP);
        }
    }

    private function failUp(ServerSizeSchedule $schedule, string $reason): void
    {
        $schedule->update(['status' => SizeScheduleStatus::Failed, 'note' => $this->clip($reason)]);
        $this->notify($schedule, ServerSizeScheduleNotification::NOT_UP);
    }

    private function notify(ServerSizeSchedule $schedule, string $event): void
    {
        $server = $schedule->server->refresh();
        Log::info('Server size schedule', ['server' => $server->slug, 'schedule' => $schedule->id, 'event' => $event, 'note' => $schedule->note]);
        $planner = $schedule->user;
        $people = collect([$server->user ?? $server->agency?->owner, $planner !== null && $server->isOwnedBy($planner) ? $planner : null])->filter()->unique('id');
        foreach ($people as $person) {
            rescue(fn () => $person->notify(new ServerSizeScheduleNotification($schedule, $event)));
        }
    }

    private function clip(string $text): string
    {
        return mb_substr($text, 0, 500);
    }
}
