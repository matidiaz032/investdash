<?php

namespace App\Domain\Inflation;

use InvalidArgumentException;

/**
 * Estima cuánto crece por mes el gasto de una categoría, comparando dos ventanas consecutivas de
 * W meses completos: la reciente y la anterior.
 *
 *   mensual = (suma reciente / suma anterior)^(1/W) - 1
 *
 * Por qué así y no una regresión: es explicable en una línea y robusto a un mes raro (promediar W meses
 * amortigua). Los centros de las dos ventanas están separados exactamente W meses, de ahí el exponente 1/W.
 *
 * Límite honesto: mide cuánto cambió lo que GASTASTE, que mezcla precio y cantidad. Es una inflación "propia"
 * aproximada, no un índice de precios. Por eso el usuario puede pisarla (InflationOverride).
 *
 * Función pura: recibe la serie, no toca la base ni el reloj.
 */
final class TrendEstimator
{
    public function __construct(
        private readonly int $window = 3,
        private readonly float $maxPlausibleMonthly = 0.10,
    ) {
        if ($window < 1) {
            throw new InvalidArgumentException('La ventana debe ser de al menos 1 mes.');
        }
    }

    public function window(): int
    {
        return $this->window;
    }

    /**
     * @param  list<int>  $monthlyTotals  totales mensuales (unidad menor) de los meses COMPLETOS, del más viejo al más nuevo,
     *                                    sin huecos (un mes sin gasto va como 0)
     */
    public function estimate(array $monthlyTotals): Trend
    {
        $w = $this->window;
        $recent = array_slice($monthlyTotals, -$w);
        $prior = count($monthlyTotals) >= 2 * $w ? array_slice($monthlyTotals, -2 * $w, $w) : [];

        $recentSum = array_sum($recent);
        $priorSum = array_sum($prior);

        if (count($monthlyTotals) < 2 * $w || $recentSum <= 0 || $priorSum <= 0) {
            return new Trend(TrendStatus::Insufficient, null, $w, (int) $recentSum, (int) $priorSum);
        }

        $monthly = ($recentSum / $priorSum) ** (1 / $w) - 1;
        $status = abs($monthly) > $this->maxPlausibleMonthly ? TrendStatus::Implausible : TrendStatus::Ok;

        return new Trend($status, $monthly, $w, (int) $recentSum, (int) $priorSum);
    }
}
