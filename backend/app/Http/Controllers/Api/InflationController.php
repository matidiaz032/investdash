<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\Inflation\InflationOverrideService;
use App\Services\Inflation\InflationService;
use App\Services\Inflation\SpendingProjection;
use App\Support\InflationPresenter;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class InflationController extends Controller
{
    private const MONTH = ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(
        private readonly InflationService $inflation,
        private readonly InflationOverrideService $overrides,
    ) {
    }

    public function rates(Request $request): JsonResponse
    {
        $v = $request->validate(['as_of' => self::MONTH]);
        $r = $this->inflation->rates($v['as_of'] ?? null);

        return response()->json(['data' => [
            'last_complete_month' => $r['last_month'],
            'rates' => array_map(InflationPresenter::rate(...), $r['rates']),
        ]]);
    }

    public function upsert(Request $request): JsonResponse
    {
        $v = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')],
            'currency' => ['required', Rule::enum(Currency::class)],
            'annual_percent' => ['required', 'numeric', 'between:' . InflationOverrideService::MIN_ANNUAL . ',' . InflationOverrideService::MAX_ANNUAL],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $o = $this->overrides->set(Category::query()->findOrFail($v['category_id']), Currency::from($v['currency']), (float) $v['annual_percent'], $v['note'] ?? null);

        return response()->json(['data' => [
            'category_id' => $o->category_id,
            'currency' => trim($o->currency),
            'annual_percent' => InflationPresenter::pct($o->annualRate()),
            'note' => $o->note,
        ]], $o->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request): Response
    {
        $v = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')],
            'currency' => ['required', Rule::enum(Currency::class)],
        ]);

        $deleted = $this->overrides->clear(Category::query()->findOrFail($v['category_id']), Currency::from($v['currency']));

        return $deleted ? response()->noContent() : response()->noContent(404);
    }

    public function projection(Request $request, SpendingProjection $projection): JsonResponse
    {
        $v = $request->validate(['as_of' => self::MONTH, 'months' => ['nullable', 'integer', 'between:1,24']]);
        $p = $projection->project($v['as_of'] ?? null, (int) ($v['months'] ?? 12));

        $m = fn (int $minor, string $cur) => MoneyPresenter::minor($minor, $cur);

        return response()->json(['data' => [
            'last_complete_month' => $p['last_month'],
            'first_projected_month' => $p['first_month'],
            'months' => $p['horizon'],
            'by_currency' => collect($p['currencies'])->map(fn ($c, $cur) => [
                'monthly_total' => array_map(fn ($x) => $m($x, $cur), $c['monthly_total_minor']),
                'horizons' => collect($c['totals'])->map(fn ($t) => [
                    'months' => $t['months'],
                    'projected' => $m($t['projected_minor'], $cur),
                    'without_inflation' => $m($t['flat_minor'], $cur),
                    'inflation_effect' => $m($t['inflation_effect_minor'], $cur),
                ])->values(),
                'categories' => array_map(fn ($l) => InflationPresenter::rate($l['rate']) + [
                    'base_monthly' => $m($l['base_minor'], $cur),
                    'projected_monthly' => array_map(fn ($x) => $m($x, $cur), $l['months_minor']),
                ], $c['lines']),
            ]),
        ]]);
    }
}
