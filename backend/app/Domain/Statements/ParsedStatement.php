<?php

namespace App\Domain\Statements;

/** Lo que se pudo leer de un resumen. Todavía NO es un dato confirmado: es una propuesta. */
final readonly class ParsedStatement
{
    /**
     * @param  array<string, int>  $balanceDue  moneda => saldo actual (lo que hay que pagar), unidad menor
     * @param  array<string, int>  $previousBalance  moneda => saldo del resumen anterior
     * @param  list<StatementLine>  $lines
     * @param  list<StatementCheck>  $checks
     * @param  array<string, int>  $futureInstallments  AAAA-MM => total de cuotas ya comprometidas (ARS), si el resumen lo informa
     * @param  list<string>  $warnings  lo que no se pudo leer o no cierra
     */
    public function __construct(
        public StatementIssuer $issuer,
        public string $closingOn,                   // Y-m-d
        public string $dueOn,                       // Y-m-d
        public array $balanceDue,
        public array $previousBalance,
        public ?int $minimumPaymentArs,
        public array $lines,
        public array $checks,
        public array $futureInstallments = [],
        public array $warnings = [],
    ) {
    }

    public function checksPass(): bool
    {
        foreach ($this->checks as $c) {
            if (! $c->ok()) {
                return false;
            }
        }

        return true;
    }

    /** Mes de VENCIMIENTO (AAAA-MM): es el mes en que sale la plata y el que usan los compromisos. */
    public function dueMonth(): string
    {
        return substr($this->dueOn, 0, 7);
    }

    /** @return list<StatementLine> */
    public function installmentLines(): array
    {
        return array_values(array_filter($this->lines, fn (StatementLine $l) => $l->isInstallmentPlan()));
    }
}
