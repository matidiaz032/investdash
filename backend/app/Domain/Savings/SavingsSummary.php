<?php

namespace App\Domain\Savings;

/** Estado del balde de ahorro. Importes en ARS, unidad menor. `currentValue` es null si nunca se tasó. */
final readonly class SavingsSummary
{
    public function __construct(
        public int $contributed,
        public int $withdrawn,
        public ?int $currentValue,
        public ?string $valuationDate,
        public ?int $gain,
        public ?float $gainPct,
    ) {
    }

    public function netContributed(): int
    {
        return $this->contributed - $this->withdrawn;
    }
}
