<?php

namespace App\Domain\Ledger;

use App\Domain\Money\Money;

/**
 * Una transacción ya parseada y normalizada, independiente del formato de origen
 * (CSV de Budge, bootstrap de Notion, etc.). El importador solo conoce esto.
 *
 * El monto es siempre positivo y en su moneda original; el signo lo da $kind.
 */
final readonly class NormalizedTransaction
{
    public function __construct(
        public string $occurredOn,          // Y-m-d
        public TransactionKind $kind,
        public Money $amount,
        public string $account,
        public ?string $category,
        public string $description,
        public ?string $note = null,
        public bool $pending = false,
    ) {
    }
}
