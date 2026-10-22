<?php

namespace Tests\Unit;

use App\Domain\Inflation\CategoryProjector;
use App\Domain\Inflation\Rates;
use App\Domain\Inflation\TrendEstimator;
use App\Domain\Inflation\TrendStatus;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class InflationDomainTest extends TestCase
{
    // ---------------------------------------------------------------- tasas

    public function test_annual_and_monthly_rates_are_inverse(): void
    {
        $this->assertEqualsWithDelta(0.0153094, Rates::annualToMonthly(0.20), 1e-6);
        $this->assertEqualsWithDelta(0.20, Rates::monthlyToAnnual(Rates::annualToMonthly(0.20)), 1e-12);
        $this->assertEqualsWithDelta(0.0, Rates::annualToMonthly(0.0), 1e-12);
    }

    public function test_a_rate_of_minus_100_percent_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Rates::annualToMonthly(-1.0);
    }

    // ---------------------------------------------------------------- tendencia

    public function test_trend_compares_the_recent_window_against_the_prior_one(): void
    {
        $t = (new TrendEstimator(3))->estimate([100, 100, 100, 110, 110, 110]);

        $this->assertSame(TrendStatus::Ok, $t->status);
        $this->assertEqualsWithDelta((330 / 300) ** (1 / 3) - 1, $t->monthlyRate, 1e-12);   // +10% en 3 meses ≈ 3,23% por mes
        $this->assertSame([330, 300], [$t->recentTotalMinor, $t->priorTotalMinor]);
        $this->assertSame(110, $t->baseMonthlyMinor());
    }

    public function test_a_flat_series_has_zero_trend_and_a_falling_one_is_negative(): void
    {
        $flat = (new TrendEstimator(3))->estimate([100, 100, 100, 100, 100, 100]);
        $this->assertEqualsWithDelta(0.0, $flat->monthlyRate, 1e-12);

        $down = (new TrendEstimator(3))->estimate([110, 110, 110, 100, 100, 100]);
        $this->assertLessThan(0, $down->monthlyRate);
        $this->assertSame(TrendStatus::Ok, $down->status);
    }

    public function test_only_the_last_two_windows_count(): void
    {
        // Un mes viejísimo fuera de las 2 ventanas no puede mover la tasa.
        $a = (new TrendEstimator(3))->estimate([100, 100, 100, 110, 110, 110]);
        $b = (new TrendEstimator(3))->estimate([9999, 100, 100, 100, 110, 110, 110]);

        $this->assertSame($a->monthlyRate, $b->monthlyRate);
    }

    public function test_without_two_full_windows_there_is_no_trend(): void
    {
        $t = (new TrendEstimator(3))->estimate([100, 100, 100, 110, 110]);

        $this->assertSame(TrendStatus::Insufficient, $t->status);
        $this->assertNull($t->monthlyRate);
        $this->assertNull($t->annualRate());
    }

    public function test_a_category_that_did_not_exist_in_the_prior_window_has_no_trend(): void
    {
        $this->assertSame(TrendStatus::Insufficient, (new TrendEstimator(3))->estimate([0, 0, 0, 50, 50, 50])->status);
        $this->assertSame(TrendStatus::Insufficient, (new TrendEstimator(3))->estimate([50, 50, 50, 0, 0, 0])->status);
    }

    public function test_an_extreme_jump_is_flagged_implausible_but_still_reported(): void
    {
        $t = (new TrendEstimator(3, 0.10))->estimate([100, 100, 100, 300, 300, 300]);

        $this->assertSame(TrendStatus::Implausible, $t->status);
        $this->assertEqualsWithDelta(3 ** (1 / 3) - 1, $t->monthlyRate, 1e-12);   // la cuenta se muestra igual
    }

    public function test_the_plausibility_threshold_is_configurable(): void
    {
        $series = [100, 100, 100, 120, 120, 120];   // ≈ 6,3% por mes

        $this->assertSame(TrendStatus::Ok, (new TrendEstimator(3, 0.10))->estimate($series)->status);
        $this->assertSame(TrendStatus::Implausible, (new TrendEstimator(3, 0.05))->estimate($series)->status);
    }

    public function test_a_window_of_zero_months_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TrendEstimator(0);
    }

    // ---------------------------------------------------------------- proyección

    public function test_projection_without_inflation_is_flat(): void
    {
        $this->assertSame([1000, 1000, 1000], (new CategoryProjector())->project(1000, 0.0, 3, 3));
    }

    public function test_projection_compounds_and_shifts_by_half_the_window(): void
    {
        // Ventana de 1 mes: el mes k vale base × (1+r)^k.
        $this->assertSame([101000, 102010], (new CategoryProjector())->project(100000, 0.01, 1, 2));

        // Ventana de 3: el promedio está centrado 1 mes antes del último → el mes 1 ya lleva 2 meses de crecimiento.
        $this->assertSame((int) round(100000 * 1.01 ** 2), (new CategoryProjector())->project(100000, 0.01, 3, 1)[0]);
    }

    public function test_projection_with_a_negative_rate_goes_down(): void
    {
        $p = (new CategoryProjector())->project(100000, -0.02, 1, 3);

        $this->assertSame([98000, 96040, 94119], $p);
    }

    public function test_projection_validates_horizon_and_base(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CategoryProjector())->project(100, 0.0, 3, 0);
    }

    public function test_projection_refuses_a_negative_base(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CategoryProjector())->project(-1, 0.0, 3, 6);
    }
}
