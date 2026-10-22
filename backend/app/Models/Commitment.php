<?php

namespace App\Models;

use App\Domain\Commitments\CommitmentKind;
use App\Domain\Commitments\InstallmentPlan;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Commitment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['kind' => CommitmentKind::class];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function currencyEnum(): Currency
    {
        return Currency::from(trim($this->currency));
    }

    /** El cálculo vive en el dominio; el modelo solo arma el plan con sus datos. */
    public function plan(): InstallmentPlan
    {
        return new InstallmentPlan(
            new Money((int) $this->installment_minor, $this->currencyEnum()),
            (int) $this->total_installments,
            (int) $this->anchor_number,
            $this->anchor_month,
            $this->cancelled_from,
        );
    }
}
