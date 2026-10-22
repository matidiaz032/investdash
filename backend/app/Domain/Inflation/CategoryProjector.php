<?php

namespace App\Domain\Inflation;

use InvalidArgumentException;

/**
 * Proyecta el gasto mensual de una categoría con una tasa mensual compuesta.
 *
 * El nivel base es el PROMEDIO de la ventana reciente de W meses, cuyo centro queda (W-1)/2 meses antes
 * del último mes completo. Por eso el mes k (k=1 es el mes siguiente al último completo) se multiplica por
 * (1+tasa)^(k + (W-1)/2): sin ese corrimiento se subestimaría el nivel actual.
 *
 * Devuelve enteros en unidad menor, redondeando cada mes (round half away from zero, el de PHP).
 */
final class CategoryProjector
{
    /** @return list<int> los $months meses proyectados, k = 1..$months */
    public function project(int $baseMonthlyMinor, float $monthlyRate, int $window, int $months): array
    {
        if ($months < 1 || $months > 60) {
            throw new InvalidArgumentException('El horizonte debe estar entre 1 y 60 meses.');
        }
        if ($baseMonthlyMinor < 0) {
            throw new InvalidArgumentException('El nivel base no puede ser negativo.');
        }

        $shift = ($window - 1) / 2;
        $out = [];
        for ($k = 1; $k <= $months; $k++) {
            $out[] = (int) round($baseMonthlyMinor * (1 + $monthlyRate) ** ($k + $shift));
        }

        return $out;
    }
}
