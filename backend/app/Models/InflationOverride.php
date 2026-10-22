<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InflationOverride extends Model
{
    protected $guarded = [];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Tasa anual como fracción (30.0000 -> 0.30). */
    public function annualRate(): float
    {
        return (float) $this->annual_percent / 100;
    }
}
