<?php

namespace App\Services\Budge;

use App\Domain\Ledger\NormalizedTransaction;

final readonly class BudgeClassification
{
    /**
     * @param  list<NormalizedTransaction>  $transactions  gastos e ingresos reales
     * @param  list<string>  $warnings  cosas raras que no frenan la importación pero conviene mirar
     */
    public function __construct(
        public array $transactions,
        public int $transfers,
        public array $warnings,
    ) {
    }
}
