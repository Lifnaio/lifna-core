@php
    $provider = \App\Enums\IntegrationProvider::class;
    $logzio = $site->integrations->first(fn($integration) => $integration->provider === $provider::Logzio);
    $newRelic = $site->integrations->first(fn($integration) => $integration->provider === $provider::NewRelic);
    $connection = fn($integration): array => match (true) {
        !$integration => ['neutral', 'Not connected'],
        !$integration->enabled => ['neutral', 'Paused'],
        $integration->last_tested_at && !$integration->last_test_ok => ['danger', 'Last test failed'],
        default => ['success', 'Connected'],
    };
    $connectionDetail = fn($integration): ?string => $integration?->last_tested_at
        ? $integration->last_test_message . ' Tested ' . $integration->last_tested_at->diffForHumans() . '.'
        : ($integration
            ? 'Key ' . $integration->maskedSecret()
            : null);
    $waitingDomain = $site->sendingDomains->first(fn($domain) => !$domain->isVerified());
    $ownSmtp = !$site->email_use_platform_relay;
    $production = $site->environments->first(fn($environment) => $environment->isProduction());
    $rows = [
        [
            'id' => 'github',
            'icon' => 'lucide:github',
            'name' => 'GitHub',
            'description' => 'Deploys the site from its repository and opens a preview for each pull request.',
            'status' => filled($site->git_remote_url) ? ['success', 'Connected'] : ['neutral', 'Not connected'],
            'detail' => filled($site->git_remote_url)
                ? preg_replace(['#^https?://(www\.)?github\.com/#i', '#\.git$#'], '', \App\Services\TenantGitMirror::remoteUrl($site))
                : null,
            'href' => route('sites.settings', [$site->slug, 'tab' => 'build']),
            'action' => filled($site->git_remote_url) ? 'Manage' : 'Connect',
        ],
        [
            'id' => 'email',
            'icon' => 'lucide:mail',
            'name' => 'Outgoing email',
            'description' => 'Password resets, contact forms and any other email your Drupal site sends.',
            'status' => match (true) {
                !$site->email_sending_enabled => ['neutral', 'Off'],
                $ownSmtp && blank($site->smtp_host) => ['warning', 'Not finished'],
                !$ownSmtp && $waitingDomain !== null => ['warning', 'Waiting for DNS'],
                default => ['success', 'On'],
            },
            'detail' => match (true) {
                !$site->email_sending_enabled => null,
                $ownSmtp => $site->smtp_host ? 'Through ' . $site->smtp_host : null,
                default => 'Sending as ' . $site->relayFromName() . ' <' . $site->relayFromAddress() . '>',
            },
            'view' => 'sites.partials.settings-email',
            'open' =>
                $waitingDomain !== null ||
                $errors->sendingDomain->isNotEmpty() ||
                $errors->hasAny(['relay_from_local', 'mode', 'smtp_host', 'smtp_port', 'smtp_from_address']),
            'action' => $site->email_sending_enabled ? 'Manage' : 'Set up',
        ],
        [
            'id' => 'logs',
            'logo' => 'logzio',
            'name' => 'Logz.io',
            'description' => 'Log shipping: sends Drupal logs from every environment, tagged with its name, to your own Logz.io account.',
            'status' => $connection($logzio),
            'detail' => $connectionDetail($logzio),
            'view' => 'sites.partials.integration-logzio',
            'open' => $errors->has('secret') && old('region'),
            'action' => $logzio ? 'Manage' : 'Connect',
        ],
    ];
    if ($provider::NewRelic->isAvailable()) {
        $rows[] = [
            'id' => 'new-relic',
            'logo' => 'newrelic',
            'name' => 'New Relic',
            'description' => 'Full request traces, slow queries and hooks, on top of the performance pages Lifna includes. Billed by New Relic.',
            'status' => $connection($newRelic),
            'detail' => $connectionDetail($newRelic),
            'view' => 'sites.partials.integration-newrelic',
            'open' => $errors->has('secret') && !old('region'),
            'action' => $newRelic ? 'Manage' : 'Connect',
        ];
    }
    if (config('lifna.performance.enabled')) {
        $rows[] = [
            'id' => 'performance',
            'icon' => 'lucide:gauge',
            'name' => 'Lifna performance',
            'description' => 'Response times, server errors, memory and the slowest pages of every environment.',
            'status' => ['success', 'Included'],
            'href' => $production ? route('sites.radar', [$site->slug, 'env' => $production->slug, 'view' => 'performance']) : null,
            'action' => 'View',
        ];
    }
@endphp
<section aria-labelledby="integrations-h">
    <h2 id="integrations-h" class="sr-only">Integrations</h2>
    <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">
        @foreach ($rows as $row)
            @include('sites.partials.integration-row', $row)
        @endforeach
    </ul>
</section>
