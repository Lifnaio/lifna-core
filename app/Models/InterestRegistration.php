<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InterestRegistration extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'email',
        'company',
        'account_type',
        'message',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'spam_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<InterestRegistration>  $query
     * @return Builder<InterestRegistration>
     */
    public function scopeNotSpam(Builder $query): Builder
    {
        return $query->whereNull('spam_at');
    }

    /**
     * @param  Builder<InterestRegistration>  $query
     * @return Builder<InterestRegistration>
     */
    public function scopeSpam(Builder $query): Builder
    {
        return $query->whereNotNull('spam_at');
    }

    public function isSpam(): bool
    {
        return $this->spam_at !== null;
    }
}
