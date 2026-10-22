<?php

namespace App\Domain\Statements;

/**
 * Un control de integridad: "esto tenía que dar X y dio Y". Un resumen con algún control en rojo
 * no se confirma solo: queda para revisión.
 */
final readonly class StatementCheck
{
    public function __construct(
        public string $name,
        public int $expectedMinor,
        public int $actualMinor,
        public string $currency,
        public int $toleranceMinor = 0,
    ) {
    }

    public function ok(): bool
    {
        return abs($this->expectedMinor - $this->actualMinor) <= $this->toleranceMinor;
    }

    public function difference(): int
    {
        return $this->actualMinor - $this->expectedMinor;
    }
}
