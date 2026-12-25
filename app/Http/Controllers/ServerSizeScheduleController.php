<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\ServerSizeSchedule;
use App\Models\User;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use App\Services\Infrastructure\ServerSizeScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** The customer's planned spells at a bigger size, set on the server's Resize page. */
class ServerSizeScheduleController extends Controller
{
    public function __construct(private readonly ServerSizeScheduleService $schedules) {}

    public function store(Request $request, Server $server): RedirectResponse
    {
        $user = $this->authorizeServer($request, $server);

        try {
            $times = $this->times($request);
            $schedule = $this->schedules->plan($server, $user, $times['type'], $times['starts'], $times['ends'], $times['timezone']);
        } catch (ServerProviderException $e) {
            return $this->backToForm($server)->withInput()->withErrors(['schedule' => $e->getMessage()]);
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('servers.size', $server) . '#busy-days');
        }

        $when = $schedule->starts_at->isFuture() ? "on {$schedule->startsLabel()}" : 'within a minute or two';

        return $this->backToForm($server)
            ->with('success', "{$server->name} goes up to {$schedule->to_server_type} {$when} and back down on {$schedule->endsLabel()} ({$schedule->zoneLabel()}).");
    }

    /** The form asks this as it changes, so the extra cost shows before anything is saved. */
    public function quote(Request $request, Server $server): JsonResponse
    {
        $this->authorizeServer($request, $server);

        try {
            $times = $this->times($request);
            $quote = $this->schedules->quote($server, $times['type'], $times['starts'], $times['ends']);
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => $e->validator->errors()->first()]);
        } catch (ServerProviderException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()]);
        }

        return response()->json([
            'ok' => true,
            'message' => $quote['days'] === 0
                ? 'No extra cost: it comes back down the same day (UTC).'
                : 'About £' . number_format($quote['extra_pence'] / 100, 2) . " extra for {$quote['days']} " . str('day')->plural($quote['days']) . ' at the bigger size.',
        ]);
    }

    public function destroy(Request $request, Server $server, ServerSizeSchedule $schedule): RedirectResponse
    {
        $this->authorizeServer($request, $server, $schedule);
        $wasUp = $schedule->status->value === 'up';
        if (! $this->schedules->cancel($schedule)) {
            return $this->backToForm($server)->withErrors(['schedule' => 'The server is being resized for this one right now, so it can\'t be cancelled. Try again in a few minutes.']);
        }

        return $this->backToForm($server)->with('success', $wasUp ? "{$server->name} stays {$server->provider_server_type}." : 'Cancelled. The server keeps its usual size.');
    }

    public function comeDown(Request $request, Server $server, ServerSizeSchedule $schedule): RedirectResponse
    {
        $this->authorizeServer($request, $server, $schedule);
        if (! $this->schedules->comeDownNow($schedule)) {
            return $this->backToForm($server)->withErrors(['schedule' => 'The server is already on its way back down.']);
        }

        return $this->backToForm($server)->with('success', "{$server->name} starts going back to {$schedule->from_server_type} within a minute or two. Its sites are offline for a few minutes while it restarts.");
    }

    private function authorizeServer(Request $request, Server $server, ?ServerSizeSchedule $schedule = null): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $server->isOwnedBy($user) && ! $server->isRevoked()
            && in_array($server->provider, array_keys(ServerCatalogue::PROVIDERS), true)
            && (! $schedule instanceof ServerSizeSchedule || $schedule->server_id === $server->id), 404);

        return $user;
    }

    /** @return array{type: string, starts: CarbonImmutable, ends: CarbonImmutable, timezone: string} */
    private function times(Request $request): array
    {
        $data = Validator::make($request->all(), [
            'size' => ['required', 'string', 'max:30'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'timezone' => ['required', 'timezone:all'],
        ], ['size' => 'Pick a bigger size.', 'starts_at' => 'Set when it goes up.', 'ends_at' => 'Set when it comes back down.'])->validate();

        // No start time means straight away; the scheduler picks it up within a minute.
        $now = now()->toImmutable()->utc();
        $starts = isset($data['starts_at']) ? CarbonImmutable::parse($data['starts_at'], $data['timezone'])->utc() : $now;
        $ends = CarbonImmutable::parse($data['ends_at'], $data['timezone'])->utc();
        $problem = match (true) {
            $starts->lt($now) => ['starts_at' => 'Pick a time that hasn\'t passed yet.'],
            $starts->gt(now()->addYear()) => ['starts_at' => 'Pick a time within the next year.'],
            $ends->lt($starts->addMinutes(ServerSizeScheduleService::MIN_MINUTES)) => ['ends_at' => 'It has to come back down at least an hour after it goes up.'],
            $ends->gt($starts->addDays(ServerSizeScheduleService::MAX_DAYS)) => ['ends_at' => 'Keep it to ' . ServerSizeScheduleService::MAX_DAYS . ' days. For longer, resize the server instead.'],
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages($problem);
        }

        return ['type' => (string) $data['size'], 'starts' => $starts, 'ends' => $ends, 'timezone' => (string) $data['timezone']];
    }

    private function backToForm(Server $server): RedirectResponse
    {
        return redirect()->to(route('servers.size', $server) . '#busy-days');
    }
}
