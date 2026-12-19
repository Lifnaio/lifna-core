<?php

namespace App\Http\Controllers;

use App\Enums\IntegrationProvider;
use App\Models\Site;
use App\Models\SiteIntegration;
use App\Services\SiteIntegrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SiteIntegrationController extends Controller
{
    public function __construct(private readonly SiteIntegrationService $integrations) {}

    public function update(Request $request, string $slug, string $provider): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $provider = IntegrationProvider::from($provider);
        abort_unless($provider->isAvailable(), 404);
        $existing = $site->integrations()->where('provider', $provider->value)->first();

        $request->merge(['secret' => preg_replace('/\s+/', '', $request->string('secret')->toString())]);
        $rules = [
            'enabled' => ['boolean'],
            'secret' => [$existing instanceof SiteIntegration ? 'nullable' : 'required', 'string', 'regex:' . $provider->secretPattern()],
        ];
        if ($provider === IntegrationProvider::Logzio) {
            $rules['region'] = ['required', Rule::in(array_keys(SiteIntegration::LOGZIO_REGIONS))];
            $rules['min_level'] = ['required', Rule::in(array_keys(SiteIntegration::LOG_LEVELS))];
        }
        $validated = $request->validate($rules, [
            'secret.required' => "Enter your {$provider->label()} {$provider->secretLabel()}.",
            'secret.regex' => "That doesn't look like a {$provider->label()} {$provider->secretLabel()}.",
        ]);

        $settings = $provider === IntegrationProvider::Logzio
            ? ['region' => $validated['region'], 'min_level' => $validated['min_level']]
            : [];

        $this->integrations->save($site, $provider, $settings, $validated['secret'] ?? null, $request->boolean('enabled', true), $request->user());

        return redirect(route('sites.settings', $site->slug) . '#' . $provider->category())
            ->with('success', "{$provider->label()} settings saved and environments restarted to apply.");
    }

    public function destroy(Request $request, string $slug, string $provider): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $provider = IntegrationProvider::from($provider);

        $this->integrations->disconnect($site, $provider, $request->user());

        return redirect(route('sites.settings', $site->slug) . '#' . $provider->category())
            ->with('success', "{$provider->label()} disconnected.");
    }

    public function test(string $slug, string $provider): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $provider = IntegrationProvider::from($provider);
        abort_unless($provider === IntegrationProvider::Logzio, 404);

        $integration = $site->integrations()->where('provider', $provider->value)->firstOrFail();
        $ok = $this->integrations->sendTestLog($integration);

        return redirect(route('sites.settings', $site->slug) . '#' . $provider->category())
            ->with($ok ? 'success' : 'error', (string) $integration->last_test_message);
    }
}
