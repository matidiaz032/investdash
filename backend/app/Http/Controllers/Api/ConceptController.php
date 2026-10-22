<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Models\KindRule;
use App\Services\Classification\ConceptStatsQuery;
use App\Services\Classification\KindResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * TODOS los conceptos de gasto (clasificados o no) con su tipo vigente y cuánto pesan. Es lo que alimenta el
 * administrador de categorías: ahí se ve qué regla aplica a cada concepto y de dónde viene (propia o heredada).
 */
class ConceptController extends Controller
{
    public function index(Request $request, ConceptStatsQuery $stats, KindResolver $resolver): JsonResponse
    {
        $v = $request->validate(['category_id' => ['nullable', 'integer', 'min:1']]);

        $rules = KindRule::query()->get()->keyBy(fn ($r) => $r->category_id . '|' . $r->concept_key);
        $items = [];
        foreach ($stats->all() as $st) {
            if (isset($v['category_id']) && $st->categoryId !== (int) $v['category_id']) {
                continue;
            }
            $own = $rules[$st->categoryId . '|' . $st->conceptKey] ?? null;
            $inherited = $rules[$st->categoryId . '|'] ?? null;
            $effective = $resolver->resolve($st->categoryId, $st->conceptKey);
            $cur = Currency::from($st->currency);

            $items[] = [
                'category' => ['id' => $st->categoryId, 'name' => $st->categoryName],
                'concept' => ['key' => $st->conceptKey, 'sample' => $st->sampleDescription],
                'currency' => $st->currency,
                'kind' => $effective?->value,
                'rule' => $own !== null ? 'concept' : ($inherited !== null ? 'category' : null),
                'rule_id' => $own?->id,
                'seasonal' => (bool) ($own?->seasonal ?? false),
                'occurrences' => $st->occurrences,
                'months_present' => $st->monthsPresent,
                'window_months' => $st->windowMonths,
                'average_monthly' => ['amount' => (new Money($st->averageMonthlyMinor(), $cur))->toDecimalString(), 'currency' => $st->currency],
                'variation' => round($st->variation(), 2),
                '_sort' => $st->totalMinor,
            ];
        }

        usort($items, fn ($a, $b) => $b['_sort'] <=> $a['_sort']);

        return response()->json(['data' => array_map(function ($i) {
            unset($i['_sort']);

            return $i;
        }, $items)]);
    }
}
