<?php

namespace App\Support;

use App\Services\Inflation\CategoryRate;

/** Cómo salen las tasas por la API. Las tasas son porcentajes (número), no dinero: 2.5 = 2,5%. */
final class InflationPresenter
{
    public static function pct(?float $fraction): ?float
    {
        return $fraction === null ? null : round($fraction * 100, 2);
    }

    public static function rate(CategoryRate $r): array
    {
        $t = $r->trend;

        return [
            'category_id' => $r->categoryId,
            'category' => $r->categoryName,
            'currency' => $r->currency,
            'own_trend' => [
                'status' => $t->status->value,
                'monthly_percent' => self::pct($t->monthlyRate),
                'annual_percent' => self::pct($t->annualRate()),
                'window_months' => $t->window,
                'recent' => MoneyPresenter::minor($t->recentTotalMinor, $r->currency),
                'prior' => MoneyPresenter::minor($t->priorTotalMinor, $r->currency),
            ],
            'override' => $r->overrideAnnual === null ? null : ['annual_percent' => self::pct($r->overrideAnnual), 'note' => $r->overrideNote],
            'effective' => [
                'source' => $r->source(),
                'monthly_percent' => self::pct($r->effectiveMonthly()),
                'annual_percent' => self::pct($r->effectiveAnnual()),
            ],
        ];
    }
}
