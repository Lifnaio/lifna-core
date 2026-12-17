<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\EnvironmentMoveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class AdminEnvironmentMoveController extends Controller
{
    public function store(Request $request, Environment $environment, EnvironmentMoveService $moves): RedirectResponse
    {
        $data = $request->validate([
            'server_id' => ['required', 'integer', Rule::exists('servers', 'id')],
        ]);
        $target = Server::query()->whereKey($data['server_id'])->firstOrFail();
        $site = $environment->site;
        $back = redirect()->back(fallback: $site instanceof Site ? route('sites.show', $site->slug) : route('dashboard'));

        try {
            $moves->queue($environment, $target, $request->user());
        } catch (RuntimeException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', "Moving {$environment->name} to {$target->name}. It goes into maintenance mode while its data is copied; follow it in Activity.");
    }
}
