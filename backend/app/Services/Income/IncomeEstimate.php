<?php

namespace App\Services\Income;

use App\Domain\Calendar\CalendarCoverage;
use App\Domain\Money\Money;

/**
 * Ingreso bruto esperado de un mes TRABAJADO. Se factura y se cobra el mes siguiente
 * (septiembre se trabaja y se cobra el 1-2 de octubre), por eso viaja también `paidMonth`.
 */
final readonly class IncomeEstimate
{
    public function __construct(
        public string $workMonth,
        public string $paidMonth,
        public int $workingDays,
        public Money $base,              // tarifa por día × días hábiles
        public Money $gratification,
        public Money $commission,
        public Money $gross,             // lo que se factura
        public CalendarCoverage $coverage,
    ) {
    }
}
