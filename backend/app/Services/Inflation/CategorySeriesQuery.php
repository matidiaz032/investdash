<?php

namespace App\Services\Inflation;

use App\Domain\Calendar\Month;
use App\Domain\Classification\ExpenseKind;
use App\Domain\Ledger\TransactionKind;
use App\Models\Category;
use App\Models\Transaction;
use App\Services\Classification\KindResolver;

/**
 * Gasto mensual por (categoría, moneda) de los últimos $months meses COMPLETOS, sin huecos
 * (un mes sin gasto vale 0).
 *
 * Qué NO entra: lo marcado "excluido" (inversiones...) y las categorías de la lista de exclusión de
 * la config (hoy "Cards": el pago agregado de tarjeta duplica los consumos; se resuelve en la fase 7).
 * Lo sin clasificar SÍ entra: es gasto real aunque todavía no sepamos si es fijo o variable.
 */
final class CategorySeriesQuery
{
    public function __construct(private readonly KindResolver $resolver)
    {
    }

    /**
     * @param  list<string>  $excludedCategories
     * @return array<string, array{category: Category, currency: string, totals: list<int>}>  clave "categoryId|ARS"
     */
    public function lastCompleteMonths(string $lastMonth, int $months, array $excludedCategories = []): array
    {
        Month::assertValid($lastMonth, 'Último mes completo');
        $first = Month::add($lastMonth, -($months - 1));
        $range = [$first . '-01', date('Y-m-t', strtotime($lastMonth . '-01'))];

        $rows = Transaction::query()
            ->with('category:id,name')
            ->where('kind', TransactionKind::Expense->value)
            ->whereNotNull('category_id')
            ->whereBetween('occurred_on', $range)
            ->get(['id', 'category_id', 'concept_key', 'currency', 'occurred_on', 'amount_minor']);

        $zeros = array_fill(0, $months, 0);
        $out = [];
        foreach ($rows as $t) {
            if (in_array($t->category->name, $excludedCategories, true)) {
                continue;
            }
            if ($this->resolver->resolve($t->category_id, $t->concept_key) === ExpenseKind::Excluded) {
                continue;
            }

            $cur = trim($t->currency);
            $key = $t->category_id . '|' . $cur;
            $out[$key] ??= ['category' => $t->category, 'currency' => $cur, 'totals' => $zeros];
            $out[$key]['totals'][Month::diff($first, $t->occurred_on->format('Y-m'))] += $t->amount_minor;
        }

        return $out;
    }
}
