<?php

namespace App\Domain\Statements;

use App\Domain\Money\Currency;

/**
 * Un renglón de un resumen. El monto va CON signo: lo que suma a la deuda es positivo y
 * pagos/devoluciones son negativos, así la suma de todos los renglones da el saldo actual.
 */
final readonly class StatementLine
{
    public function __construct(
        public ?string $occurredOn,                 // Y-m-d de la operación (en una cuota, la de la compra original)
        public string $description,
        public StatementLineKind $kind,
        public Currency $currency,
        public int $amountMinor,                    // con signo, en unidad menor de $currency
        public ?int $installmentNumber = null,
        public ?int $installmentTotal = null,
        public ?string $reference = null,           // comprobante / cupón, si el resumen lo trae
    ) {
    }

    public function isInstallmentPlan(): bool
    {
        return $this->installmentTotal !== null && $this->installmentTotal > 1;
    }
}
