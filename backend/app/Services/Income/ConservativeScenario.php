<?php

namespace App\Services\Income;

final readonly class ConservativeScenario
{
    /**
     * @param  list<IncomeEstimate>  $estimates  todos los meses del horizonte con calendario disponible
     * @param  list<string>  $skippedMonths  meses sin calendario de feriados cargado (no se estiman)
     */
    public function __construct(
        public array $estimates,
        public ?IncomeEstimate $minimum,     // el mes más bajo: con el que se presupuesta
        public array $skippedMonths,
        public bool $hasProvisional,         // algún mes depende de feriados todavía no oficiales
    ) {
    }
}
