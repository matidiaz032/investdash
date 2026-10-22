<?php

namespace App\Services\Inflation;

use App\Domain\Calendar\Month;
use App\Domain\Inflation\TrendEstimator;
use App\Models\InflationOverride;

/**
 * Junta lo que calcula la app (tendencia propia) con lo que decide el usuario (override).
 * Precedencia: override > tendencia propia (si es creíble) > 0%.
 *
 * El "mes de referencia" ($asOf) es el mes en curso: NO entra porque está incompleto y un mes a medio
 * camino parecería una caída de gasto. El último mes completo es el anterior.
 */
final class InflationService
{
    /** @param  list<string>  $excludedCategories */
    public function __construct(
        private readonly CategorySeriesQuery $series,
        private readonly TrendEstimator $estimator,
        private readonly array $excludedCategories = [],
    ) {
    }

    public function window(): int
    {
        return $this->estimator->window();
    }

    public static function lastCompleteMonth(?string $asOf = null): string
    {
        return Month::add($asOf ?? Month::current(), -1);
    }

    /**
     * @return array{last_month: string, rates: list<CategoryRate>, bases: array<string, int>}
     *         bases: "categoryId|ARS" => gasto mensual base (promedio de la ventana reciente)
     */
    public function rates(?string $asOf = null): array
    {
        $last = self::lastCompleteMonth($asOf);
        $w = $this->estimator->window();
        $series = $this->series->lastCompleteMonths($last, 2 * $w, $this->excludedCategories);

        $overrides = [];
        foreach (InflationOverride::query()->get() as $o) {
            $overrides[$o->category_id . '|' . trim($o->currency)] = $o;
        }

        $rates = [];
        $bases = [];
        foreach ($series as $key => $s) {
            $trend = $this->estimator->estimate($s['totals']);
            $o = $overrides[$key] ?? null;
            $rates[] = new CategoryRate($s['category']->id, $s['category']->name, $s['currency'], $trend, $o?->annualRate(), $o?->note);
            $bases[$key] = $trend->baseMonthlyMinor();
        }

        usort($rates, fn (CategoryRate $a, CategoryRate $b) => [$a->currency, -$a->trend->recentTotalMinor] <=> [$b->currency, -$b->trend->recentTotalMinor]);

        return ['last_month' => $last, 'rates' => $rates, 'bases' => $bases];
    }
}
