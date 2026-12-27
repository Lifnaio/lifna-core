<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SecurityFinding extends Model
{
    protected $fillable = [
        'site_id', 'security_audit_id', 'package', 'ecosystem', 'lockfiles', 'advisory_id', 'title', 'affected_versions', 'cve',
        'severity', 'installed_version', 'fixed_version', 'advisory_url', 'status', 'detected_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return ['detected_at' => 'datetime', 'lockfiles' => 'array'];
    }

    // Drupal.org advisories reach composer audit without a severity; their titles carry the risk level instead.
    private const string DRUPAL_TITLE_PATTERN = '/^(?<project>.+?) - (?<risk>highly critical|moderately critical|less critical|not critical|critical) - (?<issue>.+?)(?: - SA-[A-Z]+-\d{4}-\d+)?$/i';

    private const array DRUPAL_RISK_SEVERITY = [
        'highly critical' => 'critical',
        'critical' => 'critical',
        'moderately critical' => 'medium',
        'less critical' => 'low',
        'not critical' => 'low',
    ];

    private const array SEVERITY_RANK = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];

    public const string ECOSYSTEM_COMPOSER = 'composer';

    public const string ECOSYSTEM_NPM = 'npm';

    public const string STATUS_ACTIONABLE = 'actionable';

    /** Fixed on the default branch while production still runs the vulnerable version. */
    public const string STATUS_AWAITING_DEPLOY = 'awaiting_deploy';

    public const string STATUS_RESOLVED = 'resolved';

    /**
     * Everything production is still exposed to, including fixes that only need a deploy.
     *
     * @param  Builder<SecurityFinding>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_ACTIONABLE, self::STATUS_AWAITING_DEPLOY]);
    }

    public function awaitsDeploy(): bool
    {
        return $this->status === self::STATUS_AWAITING_DEPLOY;
    }

    public function isJavaScript(): bool
    {
        return $this->ecosystem === self::ECOSYSTEM_NPM;
    }

    /** @return list<string> */
    public function lockfilePaths(): array
    {
        $lockfiles = $this->getAttribute('lockfiles');

        return is_array($lockfiles) ? array_values(array_filter($lockfiles, is_string(...))) : [];
    }

    /** One of critical, high, medium, low or unrated. */
    public function normalisedSeverity(): string
    {
        $severity = strtolower(trim((string) $this->severity));
        if ($severity === 'moderate') {
            $severity = 'medium';
        }
        if (isset(self::SEVERITY_RANK[$severity])) {
            return $severity;
        }

        $risk = $this->drupalTitleParts()['risk'] ?? null;

        return $risk !== null ? (self::DRUPAL_RISK_SEVERITY[strtolower($risk)] ?? 'unrated') : 'unrated';
    }

    /** Higher is more severe; unrated is 0. */
    public function severityRank(): int
    {
        return self::SEVERITY_RANK[$this->normalisedSeverity()] ?? 0;
    }

    /** The vulnerability alone, e.g. "Cross-site scripting" from "Webform - Critical - Cross-site scripting - SA-CONTRIB-2026-0396". */
    public function shortTitle(): string
    {
        return $this->drupalTitleParts()['issue'] ?? trim((string) $this->title);
    }

    /** @return array{risk?: string, issue?: string} */
    private function drupalTitleParts(): array
    {
        if (! preg_match(self::DRUPAL_TITLE_PATTERN, trim((string) $this->title), $matches)) {
            return [];
        }

        return ['risk' => $matches['risk'], 'issue' => $matches['issue']];
    }

    /** @return BelongsTo<SecurityAudit, $this> */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(SecurityAudit::class, 'security_audit_id');
    }

    /** @return HasOne<PilotTask, $this> */
    public function task(): HasOne
    {
        return $this->hasOne(PilotTask::class);
    }
}
