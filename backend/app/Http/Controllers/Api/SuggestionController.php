<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Transaction;
use App\Services\Classification\ConceptStatsQuery;
use App\Services\Classification\KindResolver;
use App\Services\Classification\KindSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lista lo que todavía NO tiene regla, con una sugerencia y la evidencia que la respalda.
 * No escribe nada: marcar es una acción explícita del usuario (PUT /kind-rules).
 */
class SuggestionController extends Controller
{
    public function index(Request $request, ConceptStatsQuery $stats, KindResolver $resolver, KindSuggester $suggester): JsonResponse
    {
        $scope = $request->query('scope');
        abort_unless(in_array($scope, [null, 'category', 'concept'], true), 422, "scope debe ser 'category' o 'concept'.");

        $items = [];

        if ($scope !== 'concept') {
            $counts = Transaction::query()->where('kind', 'expense')->selectRaw('category_id, count(*) as n')->groupBy('category_id')->pluck('n', 'category_id');
            foreach (Category::query()->orderBy('name')->get() as $c) {
                // Categorías sin gastos (p. ej. "Salario", que solo tiene ingresos) no hay nada que clasificar.
                if (($counts[$c->id] ?? 0) === 0 || $resolver->categoryDefault($c->id) !== null) {
                    continue;
                }
                $s = $suggester->forCategoryName($c->name);
                $items[] = [
                    'scope' => 'category',
                    'category' => ['id' => $c->id, 'name' => $c->name],
                    'concept' => null,
                    'currency' => null,
                    'suggestion' => ['kind' => $s->kind?->value, 'reason' => $s->reason],
                    'evidence' => ['transactions' => (int) ($counts[$c->id] ?? 0)],
                    '_sort' => (int) ($counts[$c->id] ?? 0),
                ];
            }
        }

        if ($scope !== 'category') {
            foreach ($stats->all() as $st) {
                if ($resolver->resolve($st->categoryId, $st->conceptKey) !== null) {
                    continue;
                }
                $s = $suggester->forConcept($st);
                $items[] = [
                    'scope' => 'concept',
                    'category' => ['id' => $st->categoryId, 'name' => $st->categoryName],
                    'concept' => ['key' => $st->conceptKey, 'sample' => $st->sampleDescription],
                    'currency' => $st->currency,
                    'suggestion' => ['kind' => $s->kind?->value, 'reason' => $s->reason],
                    'evidence' => [
                        'occurrences' => $st->occurrences,
                        'months_present' => $st->monthsPresent,
                        'window_months' => $st->windowMonths,
                        'average_monthly' => [
                            'amount' => (new Money($st->averageMonthlyMinor(), Currency::from($st->currency)))->toDecimalString(),
                            'currency' => $st->currency,
                        ],
                        'variation' => round($st->variation(), 2),
                    ],
                    '_sort' => $st->totalMinor,
                ];
            }
        }

        usort($items, fn ($a, $b) => $b['_sort'] <=> $a['_sort']);
        $items = array_map(function ($i) {
            unset($i['_sort']);

            return $i;
        }, $items);

        return response()->json(['data' => $items, 'meta' => ['count' => count($items)]]);
    }
}
