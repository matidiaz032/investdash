<?php

namespace App\Services\Inflation;

use App\Domain\Inflation\Rates;
use App\Domain\Inflation\Trend;
use App\Domain\Inflation\TrendStatus;

/** La tasa de una categoría en una moneda: qué dice la tendencia, qué fijó el usuario y cuál se usa. */
final class CategoryRate
{
    public const SOURCE_OVERRIDE = 'override';
    public const SOURCE_TREND = 'trend';
    public const SOURCE_NONE = 'none';          // sin tendencia usable ni tasa del usuario: se proyecta plano (0%)

    public function __construct(
        public readonly int $categoryId,
        public readonly string $categoryName,
        public readonly string $currency,
        public readonly Trend $trend,
        public readonly ?float $overrideAnnual,
        public readonly ?string $overrideNote,
    ) {
    }

    public function source(): string
    {
        if ($this->overrideAnnual !== null) {
            return self::SOURCE_OVERRIDE;
        }

        return $this->trend->status === TrendStatus::Ok ? self::SOURCE_TREND : self::SOURCE_NONE;
    }

    public function effectiveMonthly(): float
    {
        return match ($this->source()) {
            self::SOURCE_OVERRIDE => Rates::annualToMonthly($this->overrideAnnual),
            self::SOURCE_TREND => $this->trend->monthlyRate,
            default => 0.0,
        };
    }

    public function effectiveAnnual(): float
    {
        return Rates::monthlyToAnnual($this->effectiveMonthly());
    }
}
