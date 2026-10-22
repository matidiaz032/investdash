<?php

namespace App\Domain\Availability;

/**
 * Resultado del cálculo. `options` son escenarios para comparar: la app NO elige ninguno.
 *
 * `available` = libre: lo que queda después de lo que SÍ o SÍ hay que pagar (comprometido + tarjetas) y lo esencial.
 * `leftNormal` = lo que quedaría si además gastás ocasional y gustos como siempre.
 */
final readonly class Availability
{
    /** @param  list<array{key: string, label: string, extra_to_fund: int, extra_to_savings: int, free: int}>  $options */
    public function __construct(
        public int $income,
        public int $fundContribution,
        public int $committed,
        public int $cards,
        public int $essential,
        public int $available,
        public int $occasional,
        public int $discretionary,
        public int $leftNormal,
        public int $fundGap,
        public ?int $monthsToTargetAtMinimum,
        public bool $deficit,
        public array $options,
    ) {
    }
}
