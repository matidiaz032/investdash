<?php

namespace App\Services\Inflation;

use App\Domain\Calendar\Month;
use App\Domain\Inflation\CategoryProjector;
use InvalidArgumentException;

/**
 * Gasto proyectado por categoría y moneda a H meses, con la tasa efectiva de cada una.
 *
 * Qué es y qué no es: proyecta el gasto HISTÓRICO por categoría (ledger) ajustado por inflación.
 * No suma compromisos en cuotas ni el pago agregado de tarjeta; eso se junta en el "disponible" (fase 7).
 */
final class SpendingProjection
{
    public function __construct(
        private readonly InflationService $inflation,
        private readonly CategoryProjector $projector,
    ) {
    }

    /**
     * @return array{
     *   last_month: string, first_month: string, horizon: int,
     *   currencies: array<string, array{lines: list<array>, monthly_total_minor: list<int>, totals: array<int, array{months: int, projected_minor: int, flat_minor: int, inflation_effect_minor: int}>}>
     * }
     */
    public function project(?string $asOf = null, int $horizon = 12): array
    {
        if ($horizon < 1 || $horizon > 24) {
            throw new InvalidArgumentException('El horizonte debe estar entre 1 y 24 meses.');
        }

        $r = $this->inflation->rates($asOf);
        $out = [];
        foreach ($r['rates'] as $rate) {
            $base = $r['bases'][$rate->categoryId . '|' . $rate->currency];
            $months = $this->projector->project($base, $rate->effectiveMonthly(), $this->inflation->window(), $horizon);

            $out[$rate->currency] ??= ['lines' => [], 'monthly_total_minor' => array_fill(0, $horizon, 0), 'totals' => []];
            $out[$rate->currency]['lines'][] = ['rate' => $rate, 'base_minor' => $base, 'months_minor' => $months];
            foreach ($months as $i => $m) {
                $out[$rate->currency]['monthly_total_minor'][$i] += $m;
            }
        }

        foreach ($out as $cur => $data) {
            $flat = array_sum(array_column($data['lines'], 'base_minor'));
            foreach (array_filter([6, 12, 24], fn ($h) => $h <= $horizon) as $h) {
                $projected = array_sum(array_slice($data['monthly_total_minor'], 0, $h));
                $out[$cur]['totals'][$h] = [
                    'months' => $h,
                    'projected_minor' => $projected,
                    'flat_minor' => $flat * $h,
                    'inflation_effect_minor' => $projected - $flat * $h,
                ];
            }
        }

        return ['last_month' => $r['last_month'], 'first_month' => Month::add($r['last_month'], 1), 'horizon' => $horizon, 'currencies' => $out];
    }
}
