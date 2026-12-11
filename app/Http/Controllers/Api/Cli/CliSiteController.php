<?php

namespace App\Http\Controllers\Api\Cli;

use App\Exceptions\ShellSessionLimitException;
use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\User;
use App\Services\LocalAccessTokenService;
use App\Services\ShellSessionStarter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CliSiteController extends Controller
{
    public function __construct(private readonly ShellSessionStarter $shells) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $agencyIds = $user->agencies()->pluck('agencies.id');

        // Admins see their own and agency sites here like everyone else; listing every
        // tenant would bury them. They can still address any site by slug.
        $sites = Site::query()
            ->where(fn (Builder $q) => $q->where('user_id', $user->id)->orWhereIn('agency_id', $agencyIds))
            ->with('environments')
            ->orderBy('slug')
            ->get();

        return response()->json([
            'sites' => $sites->map(fn (Site $site): array => $this->sitePayload($site))->values(),
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $site = Site::where('slug', $slug)->with('environments')->firstOrFail();
        $this->authorize('view', $site);

        return response()->json(['site' => $this->sitePayload($site)]);
    }

    public function shell(Request $request, string $slug, string $envSlug): JsonResponse
    {
        $token = $request->attributes->get('cli_token');
        if (! $token instanceof LocalAccessToken || ! $token->allows(LocalAccessTokenService::ABILITY_SHELL)) {
            return response()->json(['error' => 'This token cannot open shells. Run `lifna login` again.'], 403);
        }

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $site = Site::where('slug', $slug)->firstOrFail();
        // Same bar as the browser shell: a shell is full filesystem and drush access.
        $this->authorize('update', $site);
        $env = Environment::where('site_id', $site->id)->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'command' => ['nullable', 'array', 'min:1', 'max:200'],
            'command.*' => ['string', 'max:4096'],
            'tty' => ['nullable', 'boolean'],
        ]);

        /** @var list<string>|null $command */
        $command = isset($validated['command']) ? array_values($validated['command']) : null;

        try {
            $session = $this->shells->start(
                $user,
                $env,
                $command,
                (bool) ($validated['tty'] ?? true),
                'cli',
            );
        } catch (ShellSessionLimitException $e) {
            return response()->json(['error' => $e->getMessage()], 429);
        }

        return response()->json($session);
    }

    /**
     * @return array<string, mixed>
     */
    private function sitePayload(Site $site): array
    {
        $repository = $site->git_repository_url;
        $environments = [];
        foreach ($site->environments->sortBy('id') as $env) {
            if (! $env instanceof Environment) {
                continue;
            }
            $environments[] = [
                'slug' => $env->slug,
                'name' => $env->name,
                'type' => $env->type,
                'branch' => $env->branch,
                'status' => $env->status,
                'url' => $env->url,
                'deploy_mode' => $env->deploy_mode,
            ];
        }

        return [
            'slug' => $site->slug,
            'name' => $site->name,
            'git_url' => $repository ? $repository . '.git' : null,
            'environments' => $environments,
        ];
    }
}
