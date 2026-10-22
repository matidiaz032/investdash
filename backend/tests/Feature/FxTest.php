<?php

namespace Tests\Feature;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\FxRate;
use App\Services\Fx\FxRateService;
use App\Services\Fx\FxUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class FxTest extends TestCase
{
    use RefreshDatabase;

    private function rate(string $date, string $source, string $buy, ?string $sell = null): void
    {
        FxRate::query()->create(['rate_date' => $date, 'source' => $source, 'buy' => $buy, 'sell' => $sell ?? $buy]);
    }

    private function service(): FxRateService
    {
        return app(FxRateService::class);
    }

    // ---------------------------------------------------------------- cuál se usa

    public function test_without_any_rate_it_explains_how_to_load_one(): void
    {
        $this->expectException(FxUnavailableException::class);
        $this->expectExceptionMessage('fx:set');
        $this->service()->current();
    }

    public function test_the_most_recent_rate_wins(): void
    {
        $this->rate('2026-10-01', 'manual', '1350');
        $this->rate('2026-10-05', 'official', '1450', '1470');

        $q = $this->service()->current();

        $this->assertSame(['official', '1450.0000', '1470.0000'], [$q->source, $q->buy, $q->sell]);
    }

    public function test_on_the_same_day_the_manual_rate_beats_the_official(): void
    {
        $this->rate('2026-10-05', 'official', '1450');
        $this->rate('2026-10-05', 'manual', '1380');

        $this->assertSame(['manual', '1380.0000'], [$this->service()->current()->source, $this->service()->current()->buy]);
    }

    public function test_an_override_beats_everything_and_is_not_saved(): void
    {
        $this->rate('2026-10-05', 'manual', '1380');

        $q = $this->service()->current('1500.5');

        $this->assertSame(['override', '1500.5'], [$q->source, $q->buy]);
        $this->assertSame(1, FxRate::query()->count());
    }

    public function test_invalid_rates_are_refused(): void
    {
        foreach (['abc', '-5', '0', '12.34567', ''] as $bad) {
            try {
                $this->service()->setManual($bad);
                $this->fail("Aceptó '{$bad}'");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, FxRate::query()->count());
    }

    public function test_setting_the_manual_rate_twice_the_same_day_updates_it(): void
    {
        $this->service()->setManual('1380');
        $this->service()->setManual('1390.25');

        $this->assertSame(1, FxRate::query()->count());
        $this->assertSame('1390.2500', $this->service()->current()->buy);
    }

    // ---------------------------------------------------------------- conversión

    public function test_it_converts_each_currency_to_pesos_using_the_buy_rate(): void
    {
        $q = $this->service()->current('1000');

        $this->assertSame(500_000, $this->service()->toArs(new Money(500_000, Currency::ARS), $q)->minor);
        $this->assertSame(102_138_000, $this->service()->toArs(new Money(102_138, Currency::USD), $q)->minor);   // USD 1.021,38 × 1000
        $this->assertSame(5_000_000, $this->service()->toArs(new Money(50_000_000, Currency::USDT), $q)->minor);   // 50 USDT ≈ 50 USD
    }

    // ---------------------------------------------------------------- fuente oficial

    public function test_refresh_stores_the_official_rate_from_the_api(): void
    {
        Http::fake(['dolarapi.com/*' => Http::response(['compra' => 1405, 'venta' => 1455.5, 'fechaActualizacion' => '2026-10-21T12:00:00.000Z'])]);

        $r = $this->service()->refreshOfficial();

        $this->assertSame(['1405.0000', '1455.5000', 'official'], [$r->buy, $r->sell, $r->source]);
    }

    public function test_refreshing_twice_the_same_day_does_not_duplicate(): void
    {
        Http::fake(['dolarapi.com/*' => Http::sequence()->push(['compra' => 1400, 'venta' => 1450])->push(['compra' => 1410, 'venta' => 1460])]);

        $this->service()->refreshOfficial();
        $this->service()->refreshOfficial();

        $this->assertSame(1, FxRate::query()->count());
        $this->assertSame('1410.0000', FxRate::query()->value('buy'));
    }

    public function test_a_failing_source_raises_a_clear_error_and_stores_nothing(): void
    {
        Http::fake(['dolarapi.com/*' => Http::response('forbidden', 403)]);
        try {
            $this->service()->refreshOfficial();
            $this->fail('Debió fallar');
        } catch (FxUnavailableException $e) {
            $this->assertStringContainsString('403', $e->getMessage());
        }

        Http::fake(['dolarapi.com/*' => fn () => throw new ConnectionException('sin red')]);
        $this->expectException(FxUnavailableException::class);
        try {
            $this->service()->refreshOfficial();
        } finally {
            $this->assertSame(0, FxRate::query()->count());
        }
    }

    public function test_nonsense_from_the_source_is_rejected(): void
    {
        foreach ([['compra' => 'x', 'venta' => 1], ['compra' => 0, 'venta' => 0], ['compra' => 10, 'venta' => 5000], ['otra' => 1]] as $body) {
            Http::fake(['dolarapi.com/*' => Http::response($body)]);
            try {
                $this->service()->refreshOfficial();
                $this->fail('Aceptó ' . json_encode($body));
            } catch (FxUnavailableException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, FxRate::query()->count());
    }

    // ---------------------------------------------------------------- comandos y API

    public function test_commands(): void
    {
        Http::fake(['dolarapi.com/*' => Http::response(['compra' => 1405, 'venta' => 1455])]);

        $this->artisan('fx:show')->assertFailed();
        $this->artisan('fx:refresh')->expectsOutputToContain('1405')->assertSuccessful();
        $this->artisan('fx:set', ['rate' => '1390'])->assertSuccessful();
        $this->artisan('fx:show')->expectsOutputToContain('manual')->assertSuccessful();
        $this->artisan('fx:set', ['rate' => 'mucho'])->assertFailed();
    }

    public function test_api(): void
    {
        Http::fake(['dolarapi.com/*' => Http::response(['compra' => 1405, 'venta' => 1455])]);

        $this->getJson('/api/v1/fx')->assertStatus(422);
        $this->postJson('/api/v1/fx/refresh')->assertOk()->assertJsonPath('data.source', 'official');
        $this->putJson('/api/v1/fx/manual', ['rate' => '1390'])->assertOk()->assertJsonPath('data.buy', '1390.0000');
        $this->getJson('/api/v1/fx')->assertOk()->assertJsonPath('data.source', 'manual');
        $this->putJson('/api/v1/fx/manual', ['rate' => 'x'])->assertStatus(422);
    }

    public function test_api_reports_a_failing_source_as_502(): void
    {
        Http::fake(['dolarapi.com/*' => Http::response('', 500)]);

        $this->postJson('/api/v1/fx/refresh')->assertStatus(502);
    }
}
