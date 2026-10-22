<?php

namespace App\Models;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncomeCollection extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d'];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function money(?int $minor): ?Money
    {
        return $minor === null ? null : new Money($minor, Currency::from(trim($this->currency)));
    }

    /** Lo que se llevó PayPal según la diferencia entre lo facturado y lo recibido (null si falta alguno). */
    public function impliedFeeMinor(): ?int
    {
        if ($this->invoiced_gross_minor === null || $this->received_net_minor === null) {
            return null;
        }

        return $this->invoiced_gross_minor - $this->received_net_minor;
    }

    public function impliedFeeRate(): ?float
    {
        $fee = $this->impliedFeeMinor();

        return $fee === null || $this->invoiced_gross_minor <= 0 ? null : $fee / $this->invoiced_gross_minor;
    }

    /**
     * incomplete  falta la factura o el cobro.
     * implied     hay factura y cobro; la comisión se deduce de la diferencia (no se cargó a mano).
     * ok          la comisión cargada a mano cierra con factura - cobro.
     * mismatch    la comisión cargada a mano NO cierra: hay un dato mal.
     */
    public function reconciliation(): string
    {
        $implied = $this->impliedFeeMinor();
        if ($implied === null) {
            return 'incomplete';
        }
        if ($this->paypal_fee_minor === null) {
            return 'implied';
        }

        return $this->paypal_fee_minor === $implied ? 'ok' : 'mismatch';
    }
}
