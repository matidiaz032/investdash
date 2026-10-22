<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InflationOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class InflationApiTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const API = '/api/v1/inflation';

    private function seedFood(array $amounts = [100000, 100000, 100000, 110000, 110000, 110000]): int
    {
        $rows = [];
        foreach ($amounts as $i => $minor) {
            $rows[] = [sprintf('2026-%02d-10', 4 + $i), 'x', $minor, 'Prex', 'Comida'];
        }
        $this->ledger($rows);

        return Category::query()->where('name', 'Comida')->value('id');
    }

    public function test_rates_show_own_trend_override_and_the_rate_in_use(): void
    {
        $id = $this->seedFood();
        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => 40, 'note' => 'aumentó el súper'])->assertCreated();

        $res = $this->getJson(self::API . '/rates?as_of=2026-10')->assertOk();
        $r = $res->json('data.rates.0');

        $this->assertSame('2026-09', $res->json('data.last_complete_month'));
        $this->assertSame(['Comida', 'ARS', 'ok'], [$r['category'], $r['currency'], $r['own_trend']['status']]);
        $this->assertSame(3.23, $r['own_trend']['monthly_percent']);
        $this->assertSame(['3300.00', 'ARS'], array_values($r['own_trend']['recent']));
        $this->assertEquals(40, $r['override']['annual_percent']);
        $this->assertSame('override', $r['effective']['source']);
        $this->assertEquals(40, $r['effective']['annual_percent']);
    }

    public function test_setting_a_rate_is_idempotent_and_validated(): void
    {
        $id = $this->seedFood();

        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => 30])->assertCreated();
        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => 35])->assertOk()->assertJsonPath('data.annual_percent', 35);
        $this->assertSame(1, InflationOverride::query()->count());

        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => 5000])->assertStatus(422)->assertJsonValidationErrors('annual_percent');
        $this->putJson(self::API . '/overrides', ['category_id' => 999, 'currency' => 'ARS', 'annual_percent' => 5])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'EUR', 'annual_percent' => 5])->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS'])->assertStatus(422)->assertJsonValidationErrors('annual_percent');
    }

    public function test_a_negative_rate_is_allowed(): void
    {
        $id = $this->seedFood();

        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => -10])->assertCreated();
    }

    public function test_deleting_a_rate_returns_to_the_trend(): void
    {
        $id = $this->seedFood();
        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => 30])->assertCreated();

        $this->deleteJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS'])->assertNoContent();
        $this->deleteJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS'])->assertNotFound();

        $this->assertSame('trend', $this->getJson(self::API . '/rates?as_of=2026-10')->json('data.rates.0.effective.source'));
    }

    public function test_projection_has_horizons_categories_and_money_as_strings(): void
    {
        $this->seedFood([100000, 100000, 100000, 100000, 100000, 100000]);

        $res = $this->getJson(self::API . '/projection?as_of=2026-10&months=12')->assertOk();
        $ars = $res->json('data.by_currency.ARS');

        $this->assertSame('2026-10', $res->json('data.first_projected_month'));
        $this->assertCount(12, $ars['monthly_total']);
        $this->assertSame([6, 12], array_column($ars['horizons'], 'months'));
        $this->assertSame(['6000.00', 'ARS'], array_values($ars['horizons'][0]['projected']));
        $this->assertSame('0.00', $ars['horizons'][0]['inflation_effect']['amount']);
        $this->assertSame('Comida', $ars['categories'][0]['category']);
        $this->assertCount(12, $ars['categories'][0]['projected_monthly']);
        $this->assertSame('1000.00', $ars['categories'][0]['base_monthly']['amount']);
    }

    public function test_projection_follows_a_rate_change(): void
    {
        $id = $this->seedFood([100000, 100000, 100000, 100000, 100000, 100000]);
        $before = $this->getJson(self::API . '/projection?as_of=2026-10')->json('data.by_currency.ARS.horizons.1.projected.amount');

        $this->putJson(self::API . '/overrides', ['category_id' => $id, 'currency' => 'ARS', 'annual_percent' => 60])->assertCreated();
        $after = $this->getJson(self::API . '/projection?as_of=2026-10')->json('data.by_currency.ARS.horizons.1.projected.amount');

        $this->assertGreaterThan((float) $before, (float) $after);
    }

    public function test_query_validation(): void
    {
        $this->getJson(self::API . '/rates?as_of=2026-13')->assertStatus(422);
        $this->getJson(self::API . '/projection?months=0')->assertStatus(422);
        $this->getJson(self::API . '/projection?months=25')->assertStatus(422);
    }

    public function test_without_ledger_everything_is_empty(): void
    {
        $this->assertSame([], $this->getJson(self::API . '/rates?as_of=2026-10')->json('data.rates'));
        $this->assertSame([], $this->getJson(self::API . '/projection?as_of=2026-10')->json('data.by_currency'));
    }

    public function test_inflation_is_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API . '/rates')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->putJson(self::API . '/overrides', [])->assertForbidden();
    }
}
