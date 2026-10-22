<?php

namespace App\Domain\Inflation;

/** Resultado de estimar la tendencia propia de una serie. `monthlyRate` es null si no hay datos suficientes. */
final class Trend
{
    public function __construct(
        public readonly TrendStatus $status,
        public readonly ?float $monthlyRate,
        public readonly int $window,
        public readonly int $recentTotalMinor,
        public readonly int $priorTotalMinor,
    ) {
    }

    public function annualRate(): ?float
    {
        return $this->monthlyRate === null ? null : Rates::monthlyToAnnual($this->monthlyRate);
    }

    /** Nivel mensual "de hoy": promedio de la ventana reciente. */
    public function baseMonthlyMinor(): int
    {
        return intdiv($this->recentTotalMinor, max(1, $this->window));
    }
}
