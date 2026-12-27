<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Site;
use App\Services\StagingServerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SiteStagingServerController extends Controller
{
    public function update(Request $request, string $slug, StagingServerService $staging): RedirectResponse
    {
        $site = Site::query()->where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        abort_unless($site->isDedicated(), 404);
        $data = $request->validate([
            'staging_server_id' => ['nullable', 'integer'],
            'move_existing' => ['boolean'],
        ]);
        $user = $this->signedInUser($request);
        $server = filled($data['staging_server_id'] ?? null)
            ? $staging->choices($site, $user)->find((int) $data['staging_server_id'])
            : null;
        if (filled($data['staging_server_id'] ?? null) && ! $server instanceof Server) {
            return back()->withInput()->withErrors(['staging_server_id' => 'Choose one of your other servers for staging.']);
        }

        try {
            $result = $staging->change($site, $server, $user, (bool) ($data['move_existing'] ?? false));
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['staging_server_id' => $e->getMessage()]);
        }

        $back = to_route('sites.settings', [$site->slug, 'tab' => 'plan'])->withFragment('staging-server')->with('success', implode(' ', array_filter([
            $server instanceof Server ? "New staging and preview copies go on {$server->name}." : 'New staging and preview copies go on the same server as the live site.',
            $result['moving'] === [] ? null : 'Moving ' . implode(', ', $result['moving']) . '. Follow it in Activity.',
        ])));

        return $result['staying'] === [] ? $back : $back->with('error', collect($result['staying'])
            ->map(fn (string $why, string $name): string => "{$name} stayed where it is: {$why}")->implode(' '));
    }
}
