<?php

namespace App\Domain\Budge;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;

/** Una fila de la sección de cuentas: saldo de la cuenta al momento de exportar. */
final readonly class BudgeAccount
{
    public function __construct(
        public string $name,
        public Currency $currency,
        public Money $balance,
        public Money $available,
        public Money $creditLimit,
        public bool $isSavings,
    ) {
    }
}
