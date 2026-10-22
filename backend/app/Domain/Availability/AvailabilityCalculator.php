<?php

namespace App\Domain\Availability;

use InvalidArgumentException;

/**
 * libre = ingreso − aporte al fondo − comprometido − tarjetas − esencial
 *
 * Ocasional y gustos NO se restan: son lo que se paga con el libre y lo primero que se recorta. Se informan aparte,
 * junto con lo que quedaría (`leftNormal`) si se gasta en ellos como siempre.
 *
 * Función pura: sin base, sin reloj, sin moneda (todo llega ya convertido a ARS). Si el disponible es
 * negativo no se inventan opciones: se marca el déficit.
 */
final class AvailabilityCalculator
{
    public function calculate(AvailabilityInput $in): Availability
    {
        if ($in->fundPct < 0 || $in->fundPct > 1) {
            throw new InvalidArgumentException('El porcentaje de aporte debe estar entre 0 y 1.');
        }
        foreach (['income', 'committed', 'cards', 'essential', 'occasional', 'discretionary', 'fundCurrent', 'fundTarget'] as $f) {
            if ($in->{$f} < 0) {
                throw new InvalidArgumentException("'{$f}' no puede ser negativo.");
            }
        }

        $contribution = (int) round($in->income * $in->fundPct);
        $available = $in->income - $contribution - $in->committed - $in->cards - $in->essential;
        $gap = max(0, $in->fundTarget - $in->fundCurrent);
        $gapAfter = max(0, $gap - $contribution);

        $options = [];
        if ($available > 0) {
            $make = fn (string $key, string $label, int $toFund, int $toSavings = 0) => [
                'key' => $key, 'label' => $label, 'extra_to_fund' => $toFund, 'extra_to_savings' => $toSavings,
                'free' => $available - $toFund - $toSavings,
            ];
            if ($in->fundTarget > 0 && $gapAfter === 0) {
                // El fondo ya queda completo con el aporte de este mes: lo que sobra puede quedar libre o ir al
                // ahorro de mayor riesgo. Es una opción para comparar, no una recomendación.
                $options = [
                    $make('keep_free', 'Dejarlo libre', 0),
                    $make('half_to_savings', 'La mitad al ahorro de mayor riesgo', 0, intdiv($available, 2)),
                    $make('all_to_savings', 'Todo al ahorro de mayor riesgo', 0, $available),
                ];
            } else {
                $options = [
                    $make('minimum', 'Solo el aporte mínimo al fondo', 0),
                    $make('half_to_fund', 'La mitad del disponible también al fondo', min(intdiv($available, 2), $gapAfter)),
                    $make('complete_fund', 'Completar el fondo con el disponible', min($available, $gapAfter)),
                ];
            }
        }

        return new Availability(
            income: $in->income,
            fundContribution: $contribution,
            committed: $in->committed,
            cards: $in->cards,
            essential: $in->essential,
            available: $available,
            occasional: $in->occasional,
            discretionary: $in->discretionary,
            leftNormal: $available - $in->occasional - $in->discretionary,
            fundGap: $gap,
            monthsToTargetAtMinimum: $gap === 0 ? 0 : ($contribution > 0 ? (int) ceil($gap / $contribution) : null),
            deficit: $available < 0,
            options: $options,
        );
    }
}
