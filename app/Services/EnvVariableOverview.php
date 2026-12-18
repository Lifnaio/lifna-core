<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Collection;

class EnvVariableOverview
{
    /** @return Collection<int, Environment> */
    public function environments(Site $site): Collection
    {
        return Environment::query()->whereBelongsTo($site)->get()
            ->sortBy(fn (Environment $env): array => [$env->isProduction() ? 0 : 1, $env->id])
            ->values();
    }

    /**
     * One tab per scope: the project, then each environment.
     *
     * @return list<array{key: string, label: string, url: string, count: int, active: bool}>
     */
    public function scopes(Site $site, ?Environment $current = null): array
    {
        $scopes = [[
            'key' => 'project',
            'label' => 'Project',
            'url' => route('sites.settings', $site->slug) . '#variables',
            'count' => count($site->getEnvVarsDecrypted()),
            'active' => ! $current instanceof Environment,
        ]];

        foreach ($this->environments($site) as $env) {
            $scopes[] = [
                'key' => $env->slug,
                'label' => $env->name,
                'url' => route('environments.env-vars', [$site->slug, $env->slug]),
                'count' => count($env->getEnvVarsDecrypted()),
                'active' => $current?->is($env) ?? false,
            ];
        }

        return $scopes;
    }

    /**
     * @return list<array{key: string, masked: string, reveal_url: string, editable: bool, note: ?string}>
     */
    public function projectRows(Site $site): array
    {
        $environments = $this->environments($site);
        $rows = [];

        foreach ($site->getEnvVarsDecrypted() as $key => $value) {
            $overriddenIn = $environments
                ->filter(fn (Environment $env): bool => array_key_exists($key, $env->getEnvVarsDecrypted()))
                ->pluck('name');

            $rows[] = [
                'key' => $key,
                'masked' => $this->mask($value),
                'reveal_url' => route('sites.reveal-env-var', [$site->slug, $key]),
                'editable' => true,
                'note' => $overriddenIn->isEmpty() ? null : 'Overridden in ' . $overriddenIn->implode(', '),
            ];
        }

        return $rows;
    }

    /**
     * Variables set on this environment, and variables it inherits without overriding.
     *
     * @return array{own: list<array<string, mixed>>, inherited: list<array<string, mixed>>}
     */
    public function environmentRows(Site $site, Environment $env): array
    {
        $inherited = [];
        foreach ($site->getEnvVarsDecrypted() as $key => $value) {
            $inherited[$key] = ['value' => $value, 'from' => 'project', 'reveal_url' => route('sites.reveal-env-var', [$site->slug, $key])];
        }
        foreach ($env->inheritableAncestors() as $ancestor) {
            foreach ($ancestor->getEnvVarsDecrypted() as $key => $value) {
                $inherited[$key] = [
                    'value' => $value,
                    'from' => $ancestor->name,
                    'reveal_url' => route('environments.reveal-env-var', [$site->slug, $ancestor->slug, $key]),
                ];
            }
        }

        $own = [];
        foreach ($env->getEnvVarsDecrypted() as $key => $value) {
            $own[] = [
                'key' => $key,
                'masked' => $this->mask($value),
                'reveal_url' => route('environments.reveal-env-var', [$site->slug, $env->slug, $key]),
                'editable' => true,
                'note' => isset($inherited[$key]) ? 'Overrides ' . $inherited[$key]['from'] : null,
            ];
            unset($inherited[$key]);
        }

        $inheritedRows = [];
        foreach ($inherited as $key => $info) {
            $inheritedRows[] = [
                'key' => $key,
                'masked' => $this->mask($info['value']),
                'reveal_url' => $info['reveal_url'],
                'editable' => false,
                'note' => 'From ' . $info['from'],
            ];
        }

        return ['own' => $own, 'inherited' => $inheritedRows];
    }

    /**
     * Environments that would inherit from this scope, nearest first.
     *
     * @return Collection<int, Environment>
     */
    public function inheritors(Site $site, ?Environment $scope = null): Collection
    {
        return $this->environments($site)
            ->reject(fn (Environment $env): bool => $scope?->is($env) ?? false)
            ->filter(fn (Environment $env): bool => ! $scope instanceof Environment
                || in_array($scope->id, array_map(fn (Environment $a): int => $a->id, $env->inheritableAncestors()), true))
            ->values();
    }

    /**
     * Key => names of the inheriting environments that set their own value, so the editor can flag it.
     *
     * @return array<string, list<string>>
     */
    public function overriddenIn(Site $site, ?Environment $scope = null): array
    {
        $keys = $scope instanceof Environment ? $scope->getEnvVarsDecrypted() : $site->getEnvVarsDecrypted();
        $inheritors = $scope instanceof Environment && $scope->env_vars_inheritable === false
            ? collect()
            : $this->inheritors($site, $scope);

        $map = [];
        foreach ($inheritors as $env) {
            foreach (array_keys(array_intersect_key($env->getEnvVarsDecrypted(), $keys)) as $key) {
                $map[$key][] = $env->name;
            }
        }

        return $map;
    }

    /**
     * Masked stand-ins for the editor before it is revealed.
     *
     * @param  array<string, string>  $vars
     * @return list<array{key: string, masked: string}>
     */
    public function lockedLines(array $vars): array
    {
        return array_map(fn (string $key, string $value): array => ['key' => $key, 'masked' => $this->mask($value)], array_keys($vars), $vars);
    }

    public function mask(string $value): string
    {
        // A short value would be mostly or fully given away by its last four characters.
        return mb_strlen($value) < 12 ? '••••••••' : '••••' . mb_substr($value, -4);
    }
}
