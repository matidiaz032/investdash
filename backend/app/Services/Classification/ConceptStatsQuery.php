<?php

namespace App\Services\Classification;

use App\Domain\Ledger\TransactionKind;
use App\Models\Transaction;

/**
 * Arma las estadísticas por (categoría, concepto, moneda) a partir de los gastos importados.
 *
 * Se agrupa por moneda a propósito: mezclar pesos y dólares en un mismo coeficiente de variación
 * no tiene sentido. Para el volumen de un presupuesto personal (cientos de filas por mes) alcanza
 * con agrupar en memoria; si creciera mucho, esto se pasa a un GROUP BY en SQL.
 */
final class ConceptStatsQuery
{
    /** @return list<ConceptStat> */
    public function all(): array
    {
        $rows = Transaction::query()
            ->where('kind', TransactionKind::Expense->value)
            ->whereNotNull('category_id')
            ->with('category:id,name')
            ->get(['id', 'category_id', 'concept_key', 'description', 'currency', 'occurred_on', 'amount_minor']);

        if ($rows->isEmpty()) {
            return [];
        }

        $first = $rows->min('occurred_on');
        $last = $rows->max('occurred_on');
        $window = (($last->year - $first->year) * 12) + ($last->month - $first->month) + 1;

        $groups = [];
        foreach ($rows as $t) {
            $key = $t->category_id . '|' . $t->concept_key . '|' . trim($t->currency);
            $groups[$key]['t'][] = $t;
        }

        $out = [];
        foreach ($groups as $g) {
            /** @var \Illuminate\Support\Collection<int, Transaction> $items */
            $items = collect($g['t']);
            $perMonth = $items->groupBy(fn ($t) => $t->occurred_on->format('Y-m'))
                ->map(fn ($m) => (int) $m->sum('amount_minor'));
            $f = $items->first();

            $out[] = new ConceptStat(
                categoryId: $f->category_id,
                categoryName: $f->category->name,
                conceptKey: $f->concept_key,
                sampleDescription: $f->description,
                currency: trim($f->currency),
                occurrences: $items->count(),
                monthsPresent: $perMonth->count(),
                windowMonths: $window,
                monthlyTotals: $perMonth->values()->all(),
                totalMinor: (int) $items->sum('amount_minor'),
            );
        }

        return $out;
    }
}
