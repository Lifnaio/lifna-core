<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConsentRecord extends Model
{
    protected $fillable = ['user_id', 'type', 'version', 'accepted', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return [
            'accepted' => 'boolean',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
