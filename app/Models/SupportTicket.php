<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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

    public function site()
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

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_progress', 'waiting_user']);
    }
}
