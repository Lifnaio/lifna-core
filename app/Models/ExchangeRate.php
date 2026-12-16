<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property \Illuminate\Support\Carbon $rate_date
 * @property string $currency
 * @property string $rate_to_gbp
 * @property string $source
 */
class ExchangeRate extends Model
{
    protected $fillable = ['rate_date', 'currency', 'rate_to_gbp', 'source'];

    #[\Override]
    protected function casts(): array
    {
        return ['rate_date' => 'date'];
    }
}
