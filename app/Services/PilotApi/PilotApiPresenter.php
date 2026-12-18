<?php

namespace App\Services\PilotApi;

use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\PreviewRequest;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Services\LogRedactor;
use Illuminate\Support\Str;

/**
 * The v1 response shapes of the Pilot API. Kept apart from the MCP tool output
 * so either can change without breaking the other. Never includes secrets,
 * environment variable values or credentials.
 */
class PilotApiPresenter
{
    public function __construct(private readonly LogRedactor $redactor) {}

    /** @return array<string, mixed> */
    public function siteSummary(Site $site): array
    {
        return [
            'slug' => $site->slug,
            'name' => $site->name,
            'status' => $site->status,
            'url' => $site->main_url,
            'repository' => $this->repository($site),
        ];
    }

    /**
     * @param  iterable<Environment>  $environments
     * @return array<string, mixed>
     */
    public function site(Site $site, iterable $environments): array
    {
        $envs = [];
        foreach ($environments as $env) {
            $envs[] = $this->environment($env);
        }

        return $this->siteSummary($site) + [
            'drupal_version' => $site->drupal_version,
            'php_version' => $site->php_version,
            'previews' => [
                'limit' => config()->integer('lifna.max_preview_environments'),
                'in_use' => $site->testEnvironmentCount(),
                'stop_after_minutes' => $site->preview_auto_stop_minutes > 0 ? $site->preview_auto_stop_minutes : null,
            ],
            'open_security_findings' => $site->securityFindings()->where('status', 'actionable')->count(),
            'environments' => $envs,
        ];
    }

    /** @return array<string, mixed> */
    public function environment(Environment $env, ?Deployment $latest = null): array
    {
        $latest ??= Deployment::where('environment_id', $env->id)->latest('id')->first();

        return [
            'slug' => $env->slug,
            'name' => $env->name,
            'type' => $env->type,
            'branch' => $env->branch,
            'status' => $env->status,
            'url' => $env->url,
            'deploy_mode' => $env->deploy_mode,
            'health' => ['ok' => (bool) $env->health_ok, 'message' => $this->redactNullable($env->health_message)],
            'stops_at' => $this->iso($env->autoStopsAt()),
            'latest_deployment' => $latest instanceof Deployment ? $this->deployment($latest) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function deployment(Deployment $d): array
    {
        return [
            'id' => $d->id,
            'environment' => $d->environment?->slug,
            'branch' => $d->branch,
            'commit_sha' => $d->commit_hash,
            'commit_message' => $d->commit_message ? Str::limit((string) $d->commit_message, 200) : null,
            'status' => $d->status,
            'trigger' => $d->trigger,
            'started_at' => $this->iso($d->started_at),
            'finished_at' => $this->iso($d->finished_at),
            'duration_seconds' => $d->duration_seconds,
        ];
    }

    public function deploymentLog(Deployment $d, int $limit): string
    {
        $log = $this->redactor->redact((string) $d->log);

        return strlen($log) <= $limit ? $log : substr($log, -$limit);
    }

    /** @return array<string, mixed> */
    public function backup(Backup $b): array
    {
        return [
            'id' => $b->id,
            'type' => $b->type,
            'status' => $b->status,
            'size_bytes' => $b->size_bytes,
            'created_at' => $this->iso($b->created_at),
            'expires_at' => $this->iso($b->expires_at),
        ];
    }

    /** @return array<string, mixed> */
    public function finding(SecurityFinding $f): array
    {
        return [
            'id' => $f->id,
            'package' => $f->package,
            'advisory_id' => $f->advisory_id,
            'title' => $f->title,
            'severity' => $f->normalisedSeverity(),
            'installed_version' => $f->installed_version,
            'fixed_version' => $f->fixed_version,
            'cve' => $f->cve,
            'advisory_url' => $f->advisory_url,
            'status' => $f->status,
            'detected_at' => $this->iso($f->detected_at),
        ];
    }

    /** @return array<string, mixed> */
    public function securityUpdateRun(PilotTask $task): array
    {
        $needsReview = $task->state->value === 'needs_review';

        return [
            'id' => $task->id,
            'state' => $task->state->value,
            'label' => $task->state->label(),
            'packages' => $task->packageSummary(),
            'highest_severity' => $task->highestSeverity(),
            'branch' => $task->branch,
            'pull_request_url' => $task->pull_request_url,
            'needs_review_reason' => $needsReview ? $this->redactNullable($task->needsReviewReason()) : null,
            'advisories' => $task->advisoryFindings()->map(fn (SecurityFinding $f): array => $this->finding($f))->values()->all(),
            'url' => route('security-updates.show', [$task->site?->slug, $task->id]),
            'created_at' => $this->iso($task->created_at),
            'updated_at' => $this->iso($task->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public function preview(PreviewRequest $preview): array
    {
        $env = $preview->environment;
        $site = $preview->site;
        $removed = $preview->removed_at !== null || ! $env instanceof Environment || $env->trashed() || $env->status === 'deleting';
        $deployed = $removed ? null : Deployment::where('environment_id', $env->id)->where('status', 'success')->latest('id')->first();

        return [
            'id' => $preview->public_id,
            'site' => $site?->slug,
            'branch' => $preview->branch,
            'pull_request' => $preview->pull_request_number,
            'status' => $removed ? 'removed' : match ($env->status) {
                'provisioning' => 'building',
                'active' => 'ready',
                'paused', 'pausing' => 'stopped',
                default => $env->status,
            },
            'url' => $removed ? null : $env->url,
            'pull_request_commit_sha' => $preview->commit_sha,
            'commit_sha' => $deployed?->commit_hash,
            'last_deployed_at' => $this->iso($deployed?->finished_at),
            'health' => $removed ? null : ['ok' => (bool) $env->health_ok, 'message' => $this->redactNullable($env->health_message)],
            'stops_at' => $removed ? null : $this->iso($env->autoStopsAt()),
            'logs_url' => $removed || ! $site instanceof Site ? null : route('environments.show', [$site->slug, $env->slug]),
            'created_at' => $this->iso($preview->created_at),
            'removed_at' => $this->iso($preview->removed_at ?? $env?->deleted_at),
        ];
    }

    /** @return array{full_name: string|null, default_branch: string, hosted_on: string} */
    private function repository(Site $site): array
    {
        return [
            'full_name' => $site->githubRepositoryFullName(),
            'default_branch' => $site->git_default_branch ?: 'main',
            // "lifna" means the code is kept in Lifna's own git, not on GitHub.
            'hosted_on' => $site->type === 'github' && $site->git_provider === 'github' ? 'github' : 'lifna',
        ];
    }

    private function redactNullable(?string $text): ?string
    {
        return $text === null || $text === '' ? null : Str::limit($this->redactor->redact($text), 2000);
    }

    private function iso(mixed $date): ?string
    {
        return $date instanceof \DateTimeInterface ? $date->format(DATE_ATOM) : null;
    }
}
