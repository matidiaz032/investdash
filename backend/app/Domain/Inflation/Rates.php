<?php

namespace App\Domain\Inflation;

use InvalidArgumentException;

/**
 * Conversión entre tasa anual y mensual (interés compuesto). Las tasas NO son dinero, así que acá sí
 * se usa float; el dinero recién se vuelve a entero al final de la proyección (redondeo explícito).
 *
 *   mensual = (1 + anual)^(1/12) - 1        anual = (1 + mensual)^12 - 1
 */
final class Rates
{
    public static function annualToMonthly(float $annual): float
    {
        if ($annual <= -1) {
            throw new InvalidArgumentException('La tasa anual no puede ser -100% o menor.');
        }

        return (1 + $annual) ** (1 / 12) - 1;
    }

    public static function monthlyToAnnual(float $monthly): float
    {
        if ($monthly <= -1) {
            throw new InvalidArgumentException('La tasa mensual no puede ser -100% o menor.');
        }

        return (1 + $monthly) ** 12 - 1;
    }
}
