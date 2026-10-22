<?php

namespace App\Domain\Savings;

/**
 * Cuánto hay en el balde y cuánto ganó o perdió.
 *
 *   valor actual = última tasación + aportes − retiros posteriores a esa tasación
 *   resultado    = valor actual + retirado − aportado      (ganancia o pérdida total, en pesos)
 *
 * Sin tasación no se inventa un valor: `currentValue` queda en null y solo se informa lo aportado.
 * Función pura: recibe los movimientos ya ordenados por (fecha, id), no toca la base.
 */
final class SavingsCalculator
{
    /** @param  list<array{type: SavingsEntryType, date: string, amount: int}>  $entries  del más viejo al más nuevo */
    public function summarize(array $entries): SavingsSummary
    {
        $contributed = $withdrawn = 0;
        $valuationIndex = null;

        foreach ($entries as $i => $e) {
            match ($e['type']) {
                SavingsEntryType::Contribution => $contributed += $e['amount'],
                SavingsEntryType::Withdrawal => $withdrawn += $e['amount'],
                SavingsEntryType::Valuation => $valuationIndex = $i,
            };
        }

        if ($valuationIndex === null) {
            return new SavingsSummary($contributed, $withdrawn, null, null, null, null);
        }

        $value = $entries[$valuationIndex]['amount'];
        foreach (array_slice($entries, $valuationIndex + 1) as $e) {
            $value += match ($e['type']) {
                SavingsEntryType::Contribution => $e['amount'],
                SavingsEntryType::Withdrawal => -$e['amount'],
                default => 0,
            };
        }

        $gain = $value + $withdrawn - $contributed;

        return new SavingsSummary(
            $contributed, $withdrawn, $value, $entries[$valuationIndex]['date'], $gain,
            $contributed > 0 ? $gain / $contributed : null,
        );
    }
}
