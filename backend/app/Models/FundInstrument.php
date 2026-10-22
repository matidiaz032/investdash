<?php

namespace App\Models;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FundInstrument extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['currency' => Currency::class];
    }

    public function balance(): HasOne
    {
        return $this->hasOne(FundBalance::class);
    }

    /** Monto en la moneda de este instrumento a partir de su unidad menor. */
    public function money(int $minor): Money
    {
        return new Money($minor, $this->currency);
    }
}
