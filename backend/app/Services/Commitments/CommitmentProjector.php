<?php

namespace App\Services\Commitments;

use App\Domain\Calendar\Month;
use App\Models\Commitment;
use InvalidArgumentException;

/**
 * Cuánto pesan los compromisos mes a mes y cuánta plata se libera cuando termina cada uno.
 *
 * "Se libera" = el monto de la cuota que deja de cobrarse a partir del mes siguiente al de la
 * última cuota. Es la respuesta a "¿cuándo respiro?": se ve como evento (nombre, mes, monto) y
 * como baja del total mensual.
 *
 * Solo mira compromisos; no sabe de gastos del ledger ni de tarjetas.
 */
final class CommitmentProjector
{
    /** @param  iterable<Commitment>  $commitments */
    public function project(iterable $commitments, string $from, int $months): CommitmentProjection
    {
        Month::assertValid($from, 'Mes inicial');
        if ($months < 1 || $months > 60) {
            throw new InvalidArgumentException('El horizonte debe estar entre 1 y 60 meses.');
        }

        $timeline = [];   // moneda => mes => fila
        $releases = [];   // moneda => lista

        foreach ($commitments as $c) {
            $cur = trim($c->currency);
            $plan = $c->plan();

            for ($i = 0; $i < $months; $i++) {
                $month = Month::add($from, $i);
                $timeline[$cur][$month] ??= ['month' => $month, 'total_minor' => 0, 'count' => 0, 'installments' => []];

                $n = $plan->numberAt($month);
                if ($n === null) {
                    continue;
                }
                $timeline[$cur][$month]['total_minor'] += $plan->installment->minor;
                $timeline[$cur][$month]['count']++;
                $timeline[$cur][$month]['installments'][] = [
                    'id' => $c->id, 'name' => $c->name, 'number' => $n, 'of' => $plan->total, 'amount_minor' => $plan->installment->minor,
                ];
            }

            // Termina dentro del horizonte (y todavía no terminó antes de empezar): es un evento de liberación.
            $end = $plan->endMonth();
            if (Month::diff($from, $end) >= 0 && Month::diff($from, $end) < $months) {
                $releases[$cur][] = [
                    'id' => $c->id, 'name' => $c->name,
                    'last_installment_month' => $end,
                    'free_from_month' => $plan->freeFromMonth(),
                    'freed_minor' => $plan->installment->minor,
                ];
            }
        }

        // Aseguro que cada moneda tenga TODOS los meses (los que no tuvieron cuotas quedan en 0) y en orden.
        $out = [];
        foreach ($timeline as $cur => $rows) {
            $full = [];
            for ($i = 0; $i < $months; $i++) {
                $month = Month::add($from, $i);
                $full[] = $rows[$month] ?? ['month' => $month, 'total_minor' => 0, 'count' => 0, 'installments' => []];
            }
            $out[$cur] = $full;
        }
        foreach ($releases as $cur => &$list) {
            usort($list, fn ($a, $b) => [$a['free_from_month'], $a['name']] <=> [$b['free_from_month'], $b['name']]);
        }
        unset($list);

        return new CommitmentProjection($from, $months, $out, $releases);
    }
}
