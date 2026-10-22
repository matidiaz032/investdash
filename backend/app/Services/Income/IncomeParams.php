<?php

namespace App\Services\Income;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;

/** Parámetros de la fórmula de ingreso. Todo en USD, en unidad menor. */
final readonly class IncomeParams
{
    public function __construct(
        public Money $ratePerDay,
        public Money $gratification,
        public Money $commission,
    ) {
    }

    public static function fromConfig(): self
    {
        $c = config('investdash.income');

        return new self(
            new Money((int) $c['rate_per_day_minor'], Currency::USD),
            new Money((int) $c['gratification_minor'], Currency::USD),
            new Money((int) $c['commission_minor'], Currency::USD),
        );
    }
}
