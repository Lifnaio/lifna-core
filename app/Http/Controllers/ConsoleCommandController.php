<?php

namespace App\Http\Controllers;

use App\Exceptions\ConsoleCommandRefusedException;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ConsoleCommandService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsoleCommandController extends Controller
{
    public function __construct(private readonly ConsoleCommandService $console) {}

    public function run(Request $request, string $slug, string $envSlug): JsonResponse
    {
        [$site, $env] = $this->find($slug, $envSlug);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $validated = $request->validate([
            'command' => ['required', 'string', 'max:' . ConsoleCommandService::MAX_COMMAND_LENGTH, 'not_regex:/\x00/'],
            'confirm_production' => [$env->isProduction() ? 'accepted' : 'nullable'],
        ]);

        try {
            $action = $this->console->start($user, $env, trim((string) $validated['command']));
        } catch (ConsoleCommandRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['result_url' => route('environments.console-result', [$site->slug, $env->slug, $action->id])], 202);
    }

    public function result(Request $request, string $slug, string $envSlug, Action $action): JsonResponse
    {
        [, $env] = $this->find($slug, $envSlug);
        // Output can hold personal data, so only the person who ran the command gets it back.
        abort_unless(
            $action->environment_id === $env->id
                && $action->type === ConsoleCommandService::ACTION_TYPE
                && $action->user_id === $request->user()?->getAuthIdentifier(),
            404,
        );

        return response()->json($this->console->result($action))->header('Cache-Control', 'no-store, private');
    }

    /** @return array{Site, Environment} */
    private function find(string $slug, string $envSlug): array
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        return [$site, Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail()];
    }
}
