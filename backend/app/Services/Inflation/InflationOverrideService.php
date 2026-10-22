<?php

namespace App\Services\Inflation;

use App\Domain\Money\Currency;
use App\Models\Category;
use App\Models\InflationOverride;
use InvalidArgumentException;

/** Alta/baja de tasas fijadas por el usuario. Idempotente: PUT repetido actualiza la misma fila. */
final class InflationOverrideService
{
    public const MIN_ANNUAL = -90;     // % anual
    public const MAX_ANNUAL = 1000;

    public function set(Category $category, Currency $currency, float $annualPercent, ?string $note = null): InflationOverride
    {
        if ($annualPercent < self::MIN_ANNUAL || $annualPercent > self::MAX_ANNUAL) {
            throw new InvalidArgumentException(sprintf('La tasa anual debe estar entre %d%% y %d%%.', self::MIN_ANNUAL, self::MAX_ANNUAL));
        }

        return InflationOverride::query()->updateOrCreate(
            ['category_id' => $category->id, 'currency' => $currency->value],
            ['annual_percent' => round($annualPercent, 4), 'note' => $note],
        );
    }

    public function clear(Category $category, Currency $currency): bool
    {
        return InflationOverride::query()
            ->where('category_id', $category->id)->where('currency', $currency->value)
            ->delete() > 0;
    }
}
