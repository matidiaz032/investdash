<?php

namespace App\Domain\Commitments;

use App\Domain\Money\Money;

/** Una cuota concreta de un plan: número, mes en que se cobra y monto. */
final readonly class Installment
{
    public function __construct(
        public int $number,
        public string $month,    // AAAA-MM de vencimiento
        public Money $amount,
    ) {
    }
}
