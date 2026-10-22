<?php

namespace App\Models;

use App\Domain\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FundBalance extends Model
{
    protected $guarded = [];

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(FundInstrument::class, 'fund_instrument_id');
    }

    public function money(): Money
    {
        return $this->instrument->money($this->units_minor);
    }
}
