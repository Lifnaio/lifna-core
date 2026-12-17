<?php

namespace App\Services;

use App\Enums\IntegrationProvider;
use App\Models\Environment;
use App\Models\Site;

class SettingsNavigation
{
    /**
     * @return list<array{id: string, label: string, icon: string, hint: ?string, attention?: bool}>
     */
    public function environmentSections(Environment $env, bool $canEdit): array
    {
        $workerCount = $env->workers()->count();
        $hasCustomCommands = $env->hasCustomBuildCommands() || $env->hasCustomDeployCommands();

        $sections = [
            ['id' => 'general', 'label' => 'General', 'icon' => 'lucide:sliders-horizontal', 'hint' => $env->isManualDeploy() ? 'Manual' : 'Auto'],
            ['id' => 'build-and-deploy', 'label' => 'Build and deploy', 'icon' => 'lucide:square-code', 'hint' => $hasCustomCommands ? 'Custom' : 'Defaults'],
            ['id' => 'workers', 'label' => 'Workers', 'icon' => 'lucide:cog', 'hint' => $workerCount > 0 ? (string) $workerCount : 'None'],
            ['id' => 'variables', 'label' => 'Variables', 'icon' => 'lucide:key-round', 'hint' => $env->getPendingEnvVarsDecrypted() !== null ? 'Staged' : null, 'attention' => $env->getPendingEnvVarsDecrypted() !== null],
        ];

        if (! $env->isProduction()) {
            $sections[] = [
                'id' => 'custom-domain',
                'label' => 'Custom domain',
                'icon' => 'lucide:globe',
                'hint' => filled($env->custom_domain) ? ($env->domain_status === 'verified' ? 'Verified' : 'Needs DNS') : 'None',
                'attention' => filled($env->custom_domain) && $env->domain_status !== 'verified',
            ];

            if ($canEdit) {
                $sections[] = ['id' => 'danger-zone', 'label' => 'Danger zone', 'icon' => 'lucide:triangle-alert', 'hint' => null];
            }
        }

        return $sections;
    }

    /**
     * @return array<string, list<array{id: string, label: string, icon: string, hint: ?string, attention?: bool}>>
     */
    public function siteGroups(Site $site): array
    {
        $domains = $site->domains;
        $domainCount = $domains->isEmpty() && $site->custom_domain ? 1 : $domains->count();
        $domainsNeedingDns = $domains->isEmpty() && $site->custom_domain
            ? ($site->domain_status !== 'verified' ? 1 : 0)
            : $domains->filter(fn ($domain): bool => $domain->domain_status !== 'verified')->count();
        $buildStepCount = 0;
        foreach (array_keys(Site::BUILD_STEP_TYPES) as $type) {
            $buildStepCount += count(EnvironmentCommandService::lines($site->buildStepsFor($type)));
        }
        $addOns = collect(['Redis' => $site->redis_enabled, 'Meilisearch' => $site->meilisearch_enabled])->filter()->keys()->implode(', ');
        $hasIntegration = fn (IntegrationProvider $provider): bool => $site->integrations->contains(fn ($integration): bool => $integration->provider === $provider);

        return [
            'General' => [
                ['id' => 'site-details', 'label' => 'Site details', 'icon' => 'lucide:file-text', 'hint' => null],
                ['id' => 'team', 'label' => 'Team', 'icon' => 'lucide:users', 'hint' => $site->team->name ?? 'Personal'],
            ],
            'Domains and email' => [
                [
                    'id' => 'domains',
                    'label' => 'Domains',
                    'icon' => 'lucide:globe',
                    'hint' => $domainsNeedingDns > 0 ? $domainsNeedingDns . ' need DNS' : ($domainCount === 0 ? 'None' : (string) $domainCount),
                    'attention' => $domainsNeedingDns > 0,
                ],
                ['id' => 'cdn', 'label' => 'CDN', 'icon' => 'lucide:cloud', 'hint' => $site->hasBunnyCdn() ? 'Bunny' : 'Off'],
                [
                    'id' => 'email',
                    'label' => 'Outgoing email',
                    'icon' => 'lucide:mail',
                    'hint' => $site->email_sending_enabled ? ($site->email_use_platform_relay ? 'Lifna relay' : 'Custom SMTP') : 'Off',
                ],
            ],
            'Build and runtime' => [
                ['id' => 'runtime', 'label' => 'Runtime', 'icon' => 'lucide:cpu', 'hint' => 'PHP ' . $site->php_version],
                ['id' => 'build-commands', 'label' => 'Build steps', 'icon' => 'lucide:hammer', 'hint' => $buildStepCount === 0 ? 'None' : (string) $buildStepCount],
                ['id' => 'add-ons', 'label' => 'Add-ons', 'icon' => 'lucide:puzzle', 'hint' => $addOns ?: 'None'],
            ],
            'Monitoring' => [
                ['id' => 'logs', 'label' => 'Log shipping', 'icon' => 'lucide:scroll-text', 'hint' => $hasIntegration(IntegrationProvider::Logzio) ? 'Logz.io' : 'Off'],
                [
                    'id' => 'performance',
                    'label' => 'Performance',
                    'icon' => 'lucide:gauge',
                    'hint' => $hasIntegration(IntegrationProvider::NewRelic) ? 'New Relic' : (config('lifna.performance.enabled') ? 'Built in' : 'Off'),
                ],
            ],
            'Security and access' => [
                ['id' => 'security-updates', 'label' => 'Security updates', 'icon' => 'lucide:shield-check', 'hint' => $site->pilot_security_updates_enabled ? 'On' : 'Off'],
                ['id' => 'access', 'label' => 'Access', 'icon' => 'lucide:lock', 'hint' => count($site->accessAllowedIps()) > 0 ? 'Restricted' : 'Public'],
            ],
        ];
    }
}
