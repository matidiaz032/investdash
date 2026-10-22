<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Domain\Money\Currency;
use App\Models\Category;
use App\Models\InflationOverride;
use App\Services\Classification\KindRuleService;
use App\Services\Inflation\CategoryRate;
use App\Services\Inflation\InflationOverrideService;
use App\Services\Inflation\InflationService;
use App\Services\Inflation\SpendingProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

/**
 * "Hoy" en estos tests es octubre de 2026 (as_of = 2026-10): los meses completos son abril..septiembre.
 * Ventana 3 → reciente = jul/ago/sep, anterior = abr/may/jun.
 */
class InflationServicesTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const NOW = '2026-10';

    /** Un gasto por mes en la categoría, con los montos dados de abril a septiembre. */
    private function monthly(string $category, array $amounts, string $desc = 'x', string $account = 'Prex'): void
    {
        $rows = [];
        foreach ($amounts as $i => $minor) {
            if ($minor > 0) {
                $rows[] = [sprintf('2026-%02d-10', 4 + $i), $desc, $minor, $account, $category];
            }
        }
        $this->ledger($rows);
    }

    private function rate(string $category, string $cur = 'ARS'): CategoryRate
    {
        foreach (app(InflationService::class)->rates(self::NOW)['rates'] as $r) {
            if ($r->categoryName === $category && $r->currency === $cur) {
                return $r;
            }
        }
        $this->fail("No hay tasa para {$category} {$cur}");
    }

    public function test_the_current_month_is_left_out_because_it_is_incomplete(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);
        $this->ledger([['2026-10-02', 'octubre', 1, 'Prex', 'Comida']]);       // mes en curso: no cuenta

        $r = app(InflationService::class)->rates(self::NOW);

        $this->assertSame('2026-09', $r['last_month']);
        $this->assertSame(330, $r['rates'][0]->trend->recentTotalMinor);
    }

    public function test_own_trend_is_the_default_rate(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);

        $r = $this->rate('Comida');

        $this->assertSame(CategoryRate::SOURCE_TREND, $r->source());
        $this->assertEqualsWithDelta((330 / 300) ** (1 / 3) - 1, $r->effectiveMonthly(), 1e-12);
    }

    public function test_a_user_rate_beats_the_own_trend_and_clearing_it_brings_the_trend_back(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);
        $cat = Category::query()->where('name', 'Comida')->firstOrFail();
        $svc = app(InflationOverrideService::class);

        $svc->set($cat, Currency::ARS, 24.0, 'mi estimación');
        $r = $this->rate('Comida');
        $this->assertSame(CategoryRate::SOURCE_OVERRIDE, $r->source());
        $this->assertEqualsWithDelta(0.24, $r->effectiveAnnual(), 1e-9);
        $this->assertSame('mi estimación', $r->overrideNote);

        $this->assertTrue($svc->clear($cat, Currency::ARS));
        $this->assertSame(CategoryRate::SOURCE_TREND, $this->rate('Comida')->source());
        $this->assertFalse($svc->clear($cat, Currency::ARS));      // quitar dos veces no falla ni cambia nada
    }

    public function test_setting_the_same_rate_twice_updates_the_same_row(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);
        $cat = Category::query()->firstOrFail();
        $svc = app(InflationOverrideService::class);

        $svc->set($cat, Currency::ARS, 20.0);
        $svc->set($cat, Currency::ARS, 25.0);

        $this->assertSame(1, InflationOverride::query()->count());
        $this->assertEqualsWithDelta(25.0, (float) InflationOverride::query()->value('annual_percent'), 1e-9);
    }

    public function test_a_rate_per_currency_does_not_leak_to_the_other(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);
        $this->ledger([['2026-09-05', 'usd', 1000, 'Prex', 'Comida']], currency: Currency::USD);
        $cat = Category::query()->firstOrFail();

        app(InflationOverrideService::class)->set($cat, Currency::USD, 5.0);

        $this->assertSame(CategoryRate::SOURCE_OVERRIDE, $this->rate('Comida', 'USD')->source());
        $this->assertSame(CategoryRate::SOURCE_TREND, $this->rate('Comida', 'ARS')->source());
    }

    public function test_out_of_range_rates_are_refused(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);
        $this->expectException(InvalidArgumentException::class);
        app(InflationOverrideService::class)->set(Category::query()->firstOrFail(), Currency::ARS, 5000.0);
    }

    public function test_an_implausible_trend_is_shown_but_not_used_by_default(): void
    {
        $this->monthly('Viajes', [100, 100, 100, 900, 900, 900]);

        $r = $this->rate('Viajes');

        $this->assertSame('implausible', $r->trend->status->value);
        $this->assertNotNull($r->trend->monthlyRate);          // se ve la cuenta…
        $this->assertSame(CategoryRate::SOURCE_NONE, $r->source());
        $this->assertSame(0.0, $r->effectiveMonthly());        // …pero se proyecta plano hasta que el usuario decida
    }

    public function test_a_category_with_short_history_has_no_trend_and_is_projected_flat(): void
    {
        $this->monthly('Nuevo', [0, 0, 0, 0, 50, 50]);

        $r = $this->rate('Nuevo');

        $this->assertSame('insufficient', $r->trend->status->value);
        $this->assertSame(CategoryRate::SOURCE_NONE, $r->source());
    }

    public function test_cards_and_excluded_concepts_do_not_enter(): void
    {
        $this->monthly('Cards', [500, 500, 500, 500, 500, 500]);
        $this->monthly('Inversión', [700, 700, 700, 700, 700, 700]);
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);
        app(KindRuleService::class)->set(Category::query()->where('name', 'Inversión')->firstOrFail(), ExpenseKind::Excluded);

        $names = array_map(fn ($r) => $r->categoryName, app(InflationService::class)->rates(self::NOW)['rates']);

        $this->assertSame(['Comida'], $names);
    }

    public function test_unclassified_spending_does_count(): void
    {
        $this->monthly('Comida', [100, 100, 100, 110, 110, 110]);       // sin ninguna regla de fijo/variable

        $this->assertCount(1, app(InflationService::class)->rates(self::NOW)['rates']);
    }

    public function test_months_without_spending_count_as_zero_in_the_window(): void
    {
        $this->monthly('Luz', [100, 0, 100, 100, 0, 100]);              // junio y septiembre... mayo y agosto sin gasto

        $r = $this->rate('Luz');

        $this->assertSame([200, 200], [$r->trend->recentTotalMinor, $r->trend->priorTotalMinor]);
        $this->assertEqualsWithDelta(0.0, $r->trend->monthlyRate, 1e-12);
    }

    // ---------------------------------------------------------------- proyección

    public function test_projection_with_no_inflation_equals_the_flat_total(): void
    {
        $this->monthly('Comida', [100000, 100000, 100000, 100000, 100000, 100000]);

        $p = app(SpendingProjection::class)->project(self::NOW, 12);
        $t = $p['currencies']['ARS']['totals'];

        $this->assertSame('2026-10', $p['first_month']);
        $this->assertSame([6, 12], array_keys($t));
        $this->assertSame([600000, 600000, 0], [$t[6]['projected_minor'], $t[6]['flat_minor'], $t[6]['inflation_effect_minor']]);
        $this->assertSame(1200000, $t[12]['projected_minor']);
    }

    public function test_projection_uses_the_user_rate_and_reports_the_inflation_effect(): void
    {
        $this->monthly('Comida', [100000, 100000, 100000, 100000, 100000, 100000]);
        app(InflationOverrideService::class)->set(Category::query()->firstOrFail(), Currency::ARS, 100.0, 'duplica en un año');

        $p = app(SpendingProjection::class)->project(self::NOW, 12);
        $c = $p['currencies']['ARS'];
        $monthly = 2 ** (1 / 12) - 1;

        $this->assertSame((int) round(100000 * (1 + $monthly) ** 2), $c['monthly_total_minor'][0]);     // k=1 más el corrimiento de la ventana ((3-1)/2 = 1)
        $this->assertSame(1200000, $c['totals'][12]['flat_minor']);
        $this->assertGreaterThan(0, $c['totals'][12]['inflation_effect_minor']);
        $this->assertSame($c['totals'][12]['projected_minor'] - 1200000, $c['totals'][12]['inflation_effect_minor']);
    }

    public function test_projection_keeps_currencies_apart_and_sums_categories(): void
    {
        $this->monthly('Comida', [1000, 1000, 1000, 1000, 1000, 1000]);
        $this->monthly('Casa', [500, 500, 500, 500, 500, 500]);
        $this->ledger([['2026-08-05', 'usd', 2000, 'Prex', 'Comida']], currency: Currency::USD);

        $p = app(SpendingProjection::class)->project(self::NOW, 6);

        $this->assertSame(['ARS', 'USD'], array_keys($p['currencies']));
        $this->assertSame(1500, $p['currencies']['ARS']['monthly_total_minor'][0]);
        $this->assertCount(2, $p['currencies']['ARS']['lines']);
        $this->assertSame([6], array_keys($p['currencies']['ARS']['totals']));      // con 6 meses no se arma el total de 12
    }

    public function test_projection_without_history_is_empty_not_an_error(): void
    {
        $this->assertSame([], app(SpendingProjection::class)->project(self::NOW, 12)['currencies']);
    }

    public function test_projection_horizon_is_validated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(SpendingProjection::class)->project(self::NOW, 25);
    }
}
