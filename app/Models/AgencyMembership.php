<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencyMembership extends Model
{
    protected $fillable = ['agency_id', 'user_id', 'role', 'joined_at'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
        ];
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
