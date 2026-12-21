<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteSendingDomain extends Model
{
    /** @use HasFactory<\Database\Factories\SiteSendingDomainFactory> */
    use HasFactory;

    public const REGIONS = [
        'eu-west-1' => 'EU West (Ireland)',
        'us-east-1' => 'US East (N. Virginia)',
        'sa-east-1' => 'South America (São Paulo)',
        'ap-northeast-1' => 'Asia Pacific (Tokyo)',
    ];

    protected $fillable = [
        'site_id',
        'domain',
        'region',
        'resend_domain_id',
        'status',
        'dns_records',
        'last_checked_at',
        'verified_at',
        'check_error',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'dns_records' => 'array',
            'last_checked_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }

    public function isVerifying(): bool
    {
        return in_array($this->status, ['pending', 'temporary_failure'], true);
    }

    public function hasFailed(): bool
    {
        return in_array($this->status, ['failed', 'partially_failed'], true);
    }

    // Resend refuses a domain another Resend account already holds, which is what happens
    // when a site moves here from a platform that registered it first.
    public function registeredElsewhere(): bool
    {
        return str_contains(strtolower((string) $this->check_error), 'has been registered already');
    }

    public function suggestedAlternative(): ?string
    {
        return str_starts_with($this->domain, 'notifications.') ? null : 'notifications.' . $this->domain;
    }

    public function statusLabel(): string
    {
        return self::labelFor($this->status);
    }

    public function statusTone(): string
    {
        return self::toneFor($this->status);
    }

    public function regionLabel(): string
    {
        return self::REGIONS[$this->region] ?? $this->region;
    }

    /** @return array<int, array{record: mixed, type: mixed, name: mixed, value: mixed, priority: mixed, ttl: mixed, status: mixed}> */
    public function records(): array
    {
        return is_array($this->dns_records) ? array_values($this->dns_records) : [];
    }

    /** @return array<int, array<string, mixed>> */
    public function failingRecords(): array
    {
        return array_values(array_filter(
            $this->records(),
            fn (array $record): bool => in_array($record['status'] ?? null, ['failed', 'temporary_failure'], true),
        ));
    }

    // Laravel Cloud's four states; Resend reports a few more that fold into them.
    public static function labelFor(?string $status): string
    {
        return match ($status) {
            'verified' => 'Verified',
            'pending', 'temporary_failure', 'partially_verified' => 'Verifying',
            'failed', 'partially_failed' => 'Failed',
            default => 'Not verified',
        };
    }

    public static function toneFor(?string $status): string
    {
        return match ($status) {
            'verified' => 'success',
            'pending', 'temporary_failure', 'partially_verified' => 'info',
            'failed', 'partially_failed' => 'danger',
            default => 'warning',
        };
    }
}
