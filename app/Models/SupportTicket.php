<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class SupportTicket extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'site_id', 'environment_id', 'reference', 'subject', 'message',
        'type', 'status', 'priority', 'assigned_to', 'resolved_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    #[\Override]
    protected static function boot(): void
    {
        parent::boot();
        static::creating(function ($ticket): void {
            $ticket->reference ??= 'LF-' . strtoupper(Str::random(6));
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function environment()
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Site, $this> */
    public function site(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function replies()
    {
        return $this->hasMany(SupportTicketReply::class)->oldest();
    }

    public const array TYPES = [
        'general' => 'A question or something else',
        'deploy_issue' => 'A deploy failed',
        'domain_issue' => 'A domain or DNS problem',
        'billing_issue' => 'Billing',
        'extend_free_period' => 'More time on the free trial',
        'agency_discount' => 'Agency discount',
    ];

    /** Queue tabs on the admin side, by who has the next move. */
    public const array QUEUES = [
        'lifna' => ['open', 'in_progress'],
        'customer' => ['waiting_user'],
        'closed' => ['resolved', 'closed'],
    ];

    /** @return HasOne<SupportTicketReply, $this> */
    public function latestReply(): HasOne
    {
        return $this->hasOne(SupportTicketReply::class)->latestOfMany();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_progress', 'waiting_user']);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst(str_replace('_', ' ', (string) $this->type));
    }

    /**
     * The status in words that say who has the next move, as the customer sees it.
     *
     * @return array{0: string, 1: string}
     */
    public function customerStatus(): array
    {
        return match ($this->status) {
            'open', 'in_progress' => ['Waiting for Lifna', 'neutral'],
            'waiting_user' => ['Lifna replied', 'info'],
            'resolved' => ['Resolved', 'success'],
            default => ['Closed', 'neutral'],
        };
    }

    /**
     * The status as the Lifna team sees it in the queue.
     *
     * @return array{0: string, 1: string}
     */
    public function queueStatus(): array
    {
        return match ($this->status) {
            'open' => ['Waiting for Lifna', 'warning'],
            'in_progress' => ['In progress', 'info'],
            'waiting_user' => ['Waiting for customer', 'neutral'],
            'resolved' => ['Resolved', 'success'],
            default => ['Closed', 'neutral'],
        };
    }
}
