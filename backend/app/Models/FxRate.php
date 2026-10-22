<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FxRate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['rate_date' => 'date:Y-m-d', 'buy' => 'decimal:4', 'sell' => 'decimal:4'];
    }
}
