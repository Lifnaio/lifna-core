<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErrorIssue extends Model
{
    use MassPrunable;

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_IGNORED = 'ignored';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_RESOLVED, self::STATUS_IGNORED];

    /** Contrib and core code is "vendor" to a Drupal site owner, so it is collapsed by default. */
    private const array VENDOR_PREFIXES = [
        'vendor/', 'web/core/', 'web/modules/contrib/', 'web/themes/contrib/', 'web/profiles/contrib/',
        'web/libraries/', 'core/', 'modules/contrib/', 'themes/contrib/', 'profiles/contrib/',
    ];

    protected $fillable = [
        'environment_id', 'fingerprint', 'type', 'message', 'file', 'line', 'status', 'occurrences',
        'first_seen_commit', 'first_seen_at', 'last_seen_at', 'resolved_at', 'notified_at', 'latest_event',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
            'latest_event' => 'array',
        ];
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return HasMany<ErrorEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ErrorEvent::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function shortCommit(): ?string
    {
        return $this->first_seen_commit ? substr($this->first_seen_commit, 0, 7) : null;
    }

    public function impactedUsers(?\DateTimeInterface $since = null): int
    {
        return $this->events()
            ->whereNotNull('user_hash')
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->distinct()
            ->count('user_hash');
    }

    public function occurrencesSince(\DateTimeInterface $since): int
    {
        return $this->events()->where('created_at', '>=', $since)->count();
    }

    /**
     * @return list<array{file: ?string, line: ?int, function: ?string, vendor: bool, context: array<int, string>}>
     */
    public function stackFrames(): array
    {
        $event = $this->getAttribute('latest_event');
        $frames = is_array($event) && is_array($event['frames'] ?? null) ? $event['frames'] : [];

        $normalised = [];
        foreach ($frames as $frame) {
            if (! is_array($frame)) {
                continue;
            }

            $file = isset($frame['file']) && is_string($frame['file']) ? $frame['file'] : null;
            $context = [];
            foreach (is_array($frame['context'] ?? null) ? $frame['context'] : [] as $number => $source) {
                if (is_numeric($number) && is_string($source)) {
                    $context[(int) $number] = $source;
                }
            }

            $normalised[] = [
                'file' => $file,
                'line' => isset($frame['line']) && is_numeric($frame['line']) ? (int) $frame['line'] : null,
                'function' => isset($frame['function']) && is_string($frame['function']) ? $frame['function'] : null,
                'vendor' => self::isVendorPath($file),
                'context' => $context,
            ];
        }

        return $normalised;
    }

    public static function isVendorPath(?string $file): bool
    {
        if ($file === null || $file === '') {
            return true;
        }

        foreach (self::VENDOR_PREFIXES as $prefix) {
            if (str_starts_with($file, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('last_seen_at', '<', now()->subDays(max(1, config()->integer('lifna.error_tracking.retention_days', 30))));
    }
}
