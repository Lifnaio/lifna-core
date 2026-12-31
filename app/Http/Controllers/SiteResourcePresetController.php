<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ResourcePreset;
use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\EnvironmentMemoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SiteResourcePresetController extends Controller
{
    /** lifna:sync-environment-memory applies it within five minutes, taking memory back before it gives any out. */
    public function update(Request $request, string $slug, EnvironmentMemoryService $memory, ActionRecorder $actions): RedirectResponse
    {
        $site = Site::query()->where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        abort_if($memory->presetsFor($site) === null, 404);
        $request->validate(['resource_preset' => ['required', Rule::enum(ResourcePreset::class)]]);
        $preset = ResourcePreset::from($request->string('resource_preset')->toString());

        if ($preset !== $site->resource_preset) {
            $site->update(['resource_preset' => $preset]);
            $message = "Memory and CPU set to {$preset->label()}.";
            $actions->start('resource_preset', $site, null, $this->signedInUser($request), $message)->succeed($message);
        }

        return to_route('sites.settings', [$site->slug, 'tab' => 'services'])->withFragment('resources')
            ->with('success', "Memory and CPU set to {$preset->label()}. It takes effect within a few minutes, without a restart.");
    }
}
