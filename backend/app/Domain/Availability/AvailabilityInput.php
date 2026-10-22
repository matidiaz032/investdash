<?php

namespace App\Domain\Availability;

/** Todo en ARS, unidad menor. `fundPct` es fracción (0.10 = 10%). */
final readonly class AvailabilityInput
{
    public function __construct(
        public int $income,
        public float $fundPct,
        public int $committed,        // servicios y otros gastos de monto exacto (sin tarjetas)
        public int $cards,            // lo que vence de tarjetas ese mes (resúmenes o, si falta, cuotas)
        public int $essential,
        public int $occasional,
        public int $discretionary,
        public int $fundCurrent,
        public int $fundTarget,
    ) {
    }
}
