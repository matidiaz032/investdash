<?php

namespace Tests\Feature;

use App\Domain\Budge\FxConversion as Conv;
use App\Models\FxConversion;
use App\Models\FxRate;
use App\Models\IncomeCollection;
use App\Services\Availability\AvailabilityService;
use App\Services\Budge\BudgeCsvParser;
use App\Services\Budge\BudgeImportService;
use App\Services\Fx\FxConversionRecorder;
use App\Services\Fx\HistoricalFxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;
use Tests\Unit\BudgeCsvParserTest;

class HistoricalFxTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private function conv(string $date, string $rate, string $direction = Conv::SELL_USD, int $usdCents = 10000): void
    {
        FxConversion::query()->create([
            'occurred_on' => $date, 'direction' => $direction, 'from_account' => 'PayPal', 'to_account' => 'Prex',
            'from_currency' => 'USD', 'from_minor' => $usdCents, 'to_currency' => 'ARS', 'to_minor' => (int) round($usdCents * (float) $rate),
            'rate' => $rate, 'fingerprint' => hash('sha256', $date . $rate . $direction . $usdCents),
        ]);
    }

    private function hist(): HistoricalFxService
    {
        return app(HistoricalFxService::class);
    }

    // ---------------------------------------------------------------- registro idempotente

    public function test_importing_a_budge_export_records_its_conversions_and_a_repeat_adds_nothing(): void
    {
        $r = app(BudgeImportService::class)->import(BudgeCsvParserTest::sample(), '2026-10-14');
        $this->assertSame(1, $r->conversionsNew);
        $this->assertSame('1495.0000', FxConversion::query()->value('rate'));

        $again = app(BudgeImportService::class)->import(BudgeCsvParserTest::sample(), '2026-10-14');   // mismo lote
        $this->assertSame(0, $again->conversionsNew);
        $this->assertSame(1, FxConversion::query()->count());
    }

    public function test_overlapping_exports_do_not_duplicate_a_conversion(): void
    {
        $a = (new BudgeCsvParser())->parse(BudgeCsvParserTest::sample());
        $b = (new BudgeCsvParser())->parse(BudgeCsvParserTest::sample(['meta' => "Format version,Period,User ID\n1,01-08-2026..31-10-2026,x\n"]));

        $first = app(FxConversionRecorder::class)->record($a);
        $second = app(FxConversionRecorder::class)->record($b);

        $this->assertSame([1, 0], [$first['new'], $first['existing']]);
        $this->assertSame([0, 1], [$second['new'], $second['existing']]);
    }

    // ---------------------------------------------------------------- consulta

    public function test_the_nearest_sale_wins_and_a_tie_goes_to_the_earlier_one(): void
    {
        $this->conv('2026-09-02', '1518');
        $this->conv('2026-09-12', '1540');

        $this->assertSame(['1518.0000', 3], [$this->hist()->rateNear('2026-09-05')->rate, $this->hist()->rateNear('2026-09-05')->gapDays]);
        $this->assertSame('1540.0000', $this->hist()->rateNear('2026-09-10')->rate);
        $this->assertSame('1518.0000', $this->hist()->rateNear('2026-09-07')->rate);        // 5 y 5: gana la anterior
    }

    public function test_beyond_the_maximum_gap_there_is_no_rate_instead_of_a_stale_one(): void
    {
        $this->conv('2026-04-03', '1395');

        $this->assertNull($this->hist()->rateNear('2026-09-01'));
        $this->assertNotNull($this->hist()->rateNear('2026-04-20'));
        $this->assertNull($this->hist()->rateNear('2026-04-20', maxGapDays: 10));
    }

    public function test_purchases_of_dollars_are_not_used_as_the_sale_rate(): void
    {
        $this->conv('2026-09-02', '1530', Conv::BUY_USD);

        $this->assertNull($this->hist()->rateNear('2026-09-02'));
    }

    public function test_the_month_rate_is_the_average_weighted_by_dollars_sold(): void
    {
        $this->conv('2026-09-02', '1500', usdCents: 30000);       // 300 USD a 1500
        $this->conv('2026-09-20', '1600', usdCents: 10000);       // 100 USD a 1600

        $m = $this->hist()->rateForMonth('2026-09');

        $this->assertSame(['1525.0000', 2], [$m->rate, $m->samples]);        // (300×1500 + 100×1600) / 400
    }

    public function test_a_month_without_sales_falls_back_to_the_nearest_one(): void
    {
        $this->conv('2026-08-28', '1500');

        $this->assertSame('1500.0000', $this->hist()->rateForMonth('2026-09')->rate);
        $this->assertNull($this->hist()->rateForMonth('2027-03'));
    }

    // ---------------------------------------------------------------- uso en el disponible

    private function scenario(): void
    {
        $this->ledger([
            ['2026-07-05', 'Anthropic', 2_000, 'Prex', 'Comida'], ['2026-08-05', 'Anthropic', 2_000, 'Prex', 'Comida'], ['2026-06-05', 'Anthropic', 2_000, 'Prex', 'Comida'],
        ], currency: \App\Domain\Money\Currency::USD);
        $this->ledger([['2026-08-31', 'Cierre de ledger', 1, 'Prex', 'Salario']], \App\Domain\Ledger\TransactionKind::Income);
        IncomeCollection::query()->create(['work_month' => '2026-08', 'currency' => 'USD', 'received_net_minor' => 100_000, 'received_on' => '2026-09-02']);
        FxRate::query()->create(['rate_date' => '2026-10-22', 'source' => 'manual', 'buy' => 1550, 'sell' => 1550]);
    }

    public function test_a_collected_income_is_valued_with_the_conversion_made_around_that_date(): void
    {
        $this->scenario();
        $this->conv('2026-09-02', '1518');

        $r = app(AvailabilityService::class)->forMonth('2026-09', null, '2026-09-20');

        $this->assertSame(100_000 * 1518, $r['availability']->income);                    // USD 1.000 a 1518, no a la de hoy (1550)
        $this->assertSame(['1518.0000', 'budge'], [$r['income']['fx']['rate'], $r['income']['fx']['source']]);
    }

    public function test_without_a_nearby_conversion_the_income_uses_the_current_rate(): void
    {
        $this->scenario();
        $this->conv('2026-01-02', '1200');                                               // muy lejos del cobro

        $r = app(AvailabilityService::class)->forMonth('2026-09', null, '2026-09-20');

        $this->assertSame(100_000 * 1550, $r['availability']->income);
        $this->assertSame('manual', $r['income']['fx']['source']);
    }

    public function test_an_explicit_rate_overrides_the_history_everywhere(): void
    {
        $this->scenario();
        $this->conv('2026-09-02', '1518');

        $r = app(AvailabilityService::class)->forMonth('2026-09', '2000', '2026-09-20');

        $this->assertSame(100_000 * 2000, $r['availability']->income);
        $this->assertSame('override', $r['income']['fx']['source']);
    }

    public function test_dollar_spending_uses_each_months_real_rate_and_warns_only_when_it_had_to_guess(): void
    {
        $this->scenario();
        $this->conv('2026-06-10', '1400');
        $this->conv('2026-07-10', '1500');
        $this->conv('2026-08-10', '1600');

        $r = app(AvailabilityService::class)->forMonth('2026-09', null, '2026-09-20');

        // USD 20 por mes: a 1.400, 1.500 y 1.600 → $28.000, $30.000 y $32.000 → promedio $30.000 (3.000.000 minor).
        $this->assertSame(3_000_000, $r['availability']->essential);
        $this->assertSame(['1600.0000', 'budge'], [$r['history']['fx']['2026-08']['rate'], $r['history']['fx']['2026-08']['source']]);
        $this->assertFalse(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'cotización de hoy')));
    }

    public function test_months_with_no_conversion_nearby_fall_back_to_todays_rate_and_say_so(): void
    {
        $this->scenario();

        $r = app(AvailabilityService::class)->forMonth('2026-09', null, '2026-09-20');

        $this->assertSame(3_100_000, $r['availability']->essential);       // USD 20 × 1.550 = $31.000 por mes
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'cotización de hoy')));
    }

    // ---------------------------------------------------------------- comando y API

    public function test_the_command_backfills_from_csv_files_and_is_idempotent(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'budge') . '.csv';
        file_put_contents($file, BudgeCsvParserTest::sample());

        try {
            $this->artisan('fx:import-conversions', ['files' => [$file], '--dry-run' => true])->expectsOutputToContain('1495.0000')->assertSuccessful();
            $this->assertSame(0, FxConversion::query()->count());

            $this->artisan('fx:import-conversions', ['files' => [$file]])->expectsOutputToContain('1 nuevas')->assertSuccessful();
            $this->artisan('fx:import-conversions', ['files' => [$file]])->expectsOutputToContain('0 nuevas, 1 ya estaban')->assertSuccessful();
            $this->artisan('fx:import-conversions', ['files' => ['/no/existe-*.csv']])->expectsOutputToContain('Sin coincidencias')->assertSuccessful();
        } finally {
            @unlink($file);
        }
    }

    public function test_the_api_lists_conversions_with_monthly_averages(): void
    {
        $this->conv('2026-09-02', '1500', usdCents: 30000);
        $this->conv('2026-09-20', '1600', usdCents: 10000);
        $this->conv('2026-09-25', '1530', Conv::BUY_USD);

        $d = $this->getJson('/api/v1/fx/conversions?from=2026-09-01&to=2026-09-30')->assertOk()->json('data');

        $this->assertCount(3, $d['conversions']);
        $this->assertSame(['2026-09-25', '2026-09-20', '2026-09-02'], array_column($d['conversions'], 'date'));      // más nueva primero
        $this->assertSame('1525.0000', $d['monthly']['2026-09']['sell_rate']);
        $this->getJson('/api/v1/fx/conversions?from=ayer')->assertStatus(422);
    }
}
