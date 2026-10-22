<?php

namespace Tests\Feature;

use App\Models\FundContribution;
use App\Models\LegacySnapshot;
use App\Models\Setting;
use App\Services\Fund\Legacy\JsonFileLegacyStoreSource;
use App\Services\Fund\Legacy\LegacyFundImporter;
use Database\Seeders\FundInstrumentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FundStateApiTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = __DIR__ . '/../Fixtures/legacy_store_rev19.json';
    private const API = '/api/v1/fund/state';

    private function imported(): array
    {
        if (! is_file(self::FIXTURE)) {
            $this->markTestSkipped('Falta tests/Fixtures/legacy_store_rev19.json (datos personales, no se versionan).');
        }
        $this->seed(FundInstrumentSeeder::class);
        $raw = file_get_contents(self::FIXTURE);
        (new LegacyFundImporter(targetMonths: 2))->import(JsonFileLegacyStoreSource::parse($raw));

        return json_decode($raw, true)['state'];
    }

    private function current(): array
    {
        return $this->getJson(self::API)->assertOk()->json('data');
    }

    private function save(array $state, int $rev)
    {
        return $this->putJson(self::API, ['rev' => $rev, 'state' => $state]);
    }

    // ---------------------------------------------------------------- lectura

    public function test_without_fund_data_it_is_a_404_that_says_how_to_load_it(): void
    {
        $this->getJson(self::API)->assertNotFound()->assertJsonPath('message', fn ($m) => str_contains($m, 'fund:import-legacy'));
    }

    public function test_it_serves_the_same_shape_the_old_json_had_with_nothing_lost(): void
    {
        $legacy = $this->imported();

        $d = $this->current();

        $this->assertSame(0, $d['rev']);
        $this->assertEquals($legacy['balances'], $d['state']['balances']);
        $this->assertCount(count($legacy['contributions']), $d['state']['contributions']);
        // Cada aporte vuelve idéntico (id, fecha, importes, reparto): el round trip por enteros no altera ningún decimal.
        $byId = array_column($d['state']['contributions'], null, 'id');
        foreach ($legacy['contributions'] as $c) {
            $this->assertEquals($c, $byId[$c['id']], "Aporte {$c['id']}");
        }
        $this->assertEquals($legacy['settings']['yields'], $d['state']['settings']['yields']);
        $this->assertEquals($legacy['settings']['distribution'], $d['state']['settings']['distribution']);
        $this->assertEquals($legacy['settings']['parking'], $d['state']['settings']['parking']);
    }

    public function test_the_target_follows_the_current_policy_not_the_old_json(): void
    {
        $this->imported();

        $s = $this->current()['state']['settings'];

        $this->assertEquals(2, $s['months_of_coverage']);
        $this->assertEquals(2572000, $s['target_ars']);          // 2 meses × 1.286.000, no los 3.858.000 del JSON viejo
    }

    // ---------------------------------------------------------------- escritura

    public function test_saving_the_same_state_is_a_round_trip_that_bumps_the_revision(): void
    {
        $this->imported();
        $before = $this->current();

        $res = $this->save($before['state'], 0)->assertOk();

        $this->assertSame(1, $res->json('data.rev'));
        $after = $this->current();
        $this->assertEquals($before['state'], $after['state']);
        $this->assertSame(1, $after['rev']);
    }

    public function test_a_stale_revision_is_rejected_with_the_current_state(): void
    {
        $this->imported();
        $state = $this->current()['state'];
        $this->save($state, 0)->assertOk();

        $state['balances']['money_market_pesos'] = 1;
        $res = $this->save($state, 0)->assertStatus(409);

        $this->assertSame(1, $res->json('data.rev'));
        $this->assertEquals(331670, $res->json('data.state.balances.money_market_pesos'));      // no se pisó nada
    }

    public function test_adding_updating_and_removing_contributions(): void
    {
        $this->imported();
        $state = $this->current()['state'];

        $state['contributions'][] = ['id' => 1799999999999, 'date' => '2026-10-11', 'income' => 1450000, 'amount' => 150000, 'rate' => 1500.5,
            'alloc' => ['money_market_pesos' => ['ars' => 60000.25, 'units' => 60000.25], 'dolar_corto_plazo' => ['ars' => 89999.75, 'units' => 59.99]]];
        $this->save($state, 0)->assertOk();
        $this->assertSame(6, FundContribution::query()->count());

        $state = $this->current()['state'];
        $new = collect($state['contributions'])->firstWhere('id', 1799999999999);
        $this->assertEquals(60000.25, $new['alloc']['money_market_pesos']['units']);
        $this->assertEquals(59.99, $new['alloc']['dolar_corto_plazo']['units']);

        $state['contributions'] = array_values(array_filter($state['contributions'], fn ($c) => $c['id'] !== 1799999999999));
        $this->save($state, 1)->assertOk();
        $this->assertSame(5, FundContribution::query()->count());
    }

    public function test_settings_and_balances_are_saved(): void
    {
        $this->imported();
        $state = $this->current()['state'];
        $state['settings']['monthly_expenses'] = 1400000;
        $state['settings']['target_ars'] = 2800000;
        $state['settings']['yields']['usdt_bingx'] = 0.09;
        $state['balances']['dolar_corto_plazo'] = 160.5;
        $this->save($state, 0)->assertOk();

        $s = $this->current()['state'];

        $this->assertEquals([1400000, 2800000, 0.09, 160.5], [$s['settings']['monthly_expenses'], $s['settings']['target_ars'], $s['settings']['yields']['usdt_bingx'], $s['balances']['dolar_corto_plazo']]);
        // Lo que lee el "disponible" es la misma fuente.
        $this->assertSame(280000000, Setting::read('fund.target_minor'));
    }

    public function test_each_save_keeps_a_snapshot_of_the_previous_state(): void
    {
        $this->imported();
        $before = LegacySnapshot::query()->count();
        $state = $this->current()['state'];
        $state['balances']['dolar_corto_plazo'] = 1;

        $this->save($state, 0)->assertOk();

        $this->assertSame($before + 1, LegacySnapshot::query()->count());
        $snap = LegacySnapshot::query()->where('source', 'app')->firstOrFail();
        $this->assertEquals(150.03, json_decode($snap->payload, true)['balances']['dolar_corto_plazo']);      // el valor ANTERIOR
    }

    // ---------------------------------------------------------------- validación

    public function test_unknown_instruments_and_bad_shapes_are_refused_without_touching_data(): void
    {
        $this->imported();
        $state = $this->current()['state'];

        $bad = $state;
        $bad['balances']['bitcoin'] = 5;
        $this->save($bad, 0)->assertStatus(422);

        $bad = $state;
        $bad['contributions'][0]['alloc']['nada'] = ['ars' => 1, 'units' => 1];
        $this->save($bad, 0)->assertStatus(422);

        $bad = $state;
        $bad['contributions'][1]['id'] = $bad['contributions'][0]['id'];
        $this->save($bad, 0)->assertStatus(422);

        $bad = $state;
        $bad['contributions'][0]['date'] = 'ayer';
        $this->save($bad, 0)->assertStatus(422)->assertJsonValidationErrors('state.contributions.0.date');

        $this->putJson(self::API, ['state' => $state])->assertStatus(422)->assertJsonValidationErrors('rev');
        $this->assertSame(0, $this->current()['rev']);
        $this->assertEquals($state['balances'], $this->current()['state']['balances']);
    }

    public function test_a_failure_in_the_middle_rolls_everything_back(): void
    {
        $this->imported();
        $state = $this->current()['state'];
        $state['balances']['dolar_corto_plazo'] = 999;
        $state['contributions'][] = ['id' => 5, 'date' => '2026-10-11', 'income' => 0, 'amount' => 1, 'rate' => 1, 'alloc' => ['no_existe' => ['ars' => 1, 'units' => 1]]];

        $this->save($state, 0)->assertStatus(422);

        $this->assertEquals(150.03, $this->current()['state']['balances']['dolar_corto_plazo']);
    }

    public function test_the_fund_state_is_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->putJson(self::API, [])->assertForbidden();
    }
}
