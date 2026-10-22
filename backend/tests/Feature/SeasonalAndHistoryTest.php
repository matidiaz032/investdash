<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Models\Category;
use App\Models\FxRate;
use App\Models\IncomeCollection;
use App\Services\Availability\AvailabilityService;
use App\Services\Classification\KindRuleService;
use App\Services\Fx\FxRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class SeasonalAndHistoryTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private function base(): void
    {
        $this->ledger([
            ['2026-01-10', 'Luz', 30_000_000, 'Brubank', 'Services'],          // verano: $300.000
            ['2026-06-10', 'Luz', 10_000_000, 'Brubank', 'Services'],
            ['2026-07-10', 'Luz', 10_000_000, 'Brubank', 'Services'],
            ['2026-08-10', 'Luz', 10_000_000, 'Brubank', 'Services'],
            ['2026-07-12', 'Super', 20_000_000, 'Prex', 'Comida'],
            ['2026-08-12', 'Super', 20_000_000, 'Prex', 'Comida'],
            ['2026-06-12', 'Super', 20_000_000, 'Prex', 'Comida'],
        ]);
        $this->ledger([['2026-08-31', 'Cierre de ledger', 1, 'Prex', 'Salario']], \App\Domain\Ledger\TransactionKind::Income);       // el ledger llega a fin de agosto (si no, agosto es un mes incompleto)
        $rules = app(KindRuleService::class);
        $rules->set(Category::query()->where('name', 'Services')->firstOrFail(), ExpenseKind::Committed, 'Luz');
        $rules->set(Category::query()->where('name', 'Comida')->firstOrFail(), ExpenseKind::Essential);
        FxRate::query()->create(['rate_date' => '2026-10-22', 'source' => 'manual', 'buy' => 1000, 'sell' => 1000]);
    }

    private function services(): Category
    {
        return Category::query()->where('name', 'Services')->firstOrFail();
    }

    private function fixedFor(string $month): array
    {
        $r = app(AvailabilityService::class)->forMonth($month, null, '2026-09-15');

        return [$r["availability"]->committed, $r['history']['seasonal'], $r['warnings']];
    }

    // ---------------------------------------------------------------- estacionales

    public function test_without_the_seasonal_mark_the_fixed_is_a_plain_average(): void
    {
        $this->base();

        [$fixed, $seasonal] = $this->fixedFor('2026-09');

        $this->assertSame(10_000_000, $fixed);
        $this->assertNull($seasonal);
    }

    public function test_without_a_year_of_history_a_seasonal_fixed_uses_the_highest_recent_month(): void
    {
        $this->base();
        app(KindRuleService::class)->setSeasonal($this->services(), 'Luz', true);

        [$fixed, $seasonal, $warnings] = $this->fixedFor('2026-09');

        // Promedio jun-ago $100.000; se reemplaza por el máximo de 12 meses ($300.000, enero).
        $this->assertSame(30_000_000, $fixed);
        $this->assertSame(['max_recent', 10_000_000, 30_000_000], [$seasonal['basis'], $seasonal['average_minor'], $seasonal['estimate_minor']]);
        $this->assertTrue(collect($warnings)->contains(fn ($w) => str_contains($w, 'máximo de los últimos 12 meses')));
    }

    public function test_with_last_years_same_month_that_is_what_counts(): void
    {
        $this->base();
        $this->ledger([['2025-09-10', 'Luz', 15_000_000, 'Brubank', 'Services']]);
        app(KindRuleService::class)->setSeasonal($this->services(), 'Luz', true);

        [$fixed, $seasonal] = $this->fixedFor('2026-09');

        $this->assertSame(15_000_000, $fixed);
        $this->assertSame('last_year', $seasonal['basis']);
    }

    public function test_only_the_seasonal_concept_is_replaced_the_rest_of_the_fixed_stays_averaged(): void
    {
        $this->base();
        $this->ledger([
            ['2026-06-11', 'Internet', 5_000_000, 'Brubank', 'Services'],
            ['2026-07-11', 'Internet', 5_000_000, 'Brubank', 'Services'],
            ['2026-08-11', 'Internet', 5_000_000, 'Brubank', 'Services'],
        ]);
        app(KindRuleService::class)->set($this->services(), ExpenseKind::Committed, 'Internet');
        app(KindRuleService::class)->setSeasonal($this->services(), 'Luz', true);

        [$fixed] = $this->fixedFor('2026-09');

        $this->assertSame(5_000_000 + 30_000_000, $fixed);
    }

    public function test_a_whole_category_can_be_seasonal_and_its_concepts_inherit_it(): void
    {
        $this->base();
        $this->ledger([
            ['2026-06-05', 'Garrafa', 1_000_000, 'Efectivo', 'Gas'],
            ['2026-07-05', 'Garrafa', 4_000_000, 'Efectivo', 'Gas'],      // invierno: más garrafas
            ['2026-08-05', 'Garrafa', 1_000_000, 'Efectivo', 'Gas'],
        ]);
        $gas = Category::query()->where('name', 'Gas')->firstOrFail();
        app(KindRuleService::class)->set($gas, ExpenseKind::Committed);
        app(KindRuleService::class)->setSeasonal($gas, null, true);

        [$fixed] = $this->fixedFor('2026-09');

        // Luz promediada ($100.000) + Gas por máximo de 12 meses ($40.000) en vez de su promedio ($20.000).
        $this->assertSame(10_000_000 + 4_000_000, $fixed);
    }

    public function test_seasonal_needs_an_existing_fixed_rule(): void
    {
        $this->base();

        try {
            app(KindRuleService::class)->setSeasonal($this->services(), 'Gas', true);
            $this->fail('Aceptó un concepto sin regla');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Primero marcá', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        app(KindRuleService::class)->setSeasonal(Category::query()->where('name', 'Comida')->firstOrFail(), null, true);
    }

    public function test_api_and_command_set_the_seasonal_mark(): void
    {
        $this->base();
        $id = $this->services()->id;

        $this->putJson('/api/v1/kind-rules', ['category_id' => $id, 'kind' => 'committed', 'concept' => 'Luz', 'seasonal' => true])
            ->assertOk()->assertJsonPath('data.seasonal', true);
        $this->putJson('/api/v1/kind-rules', ['category_id' => $id, 'kind' => 'essential', 'concept' => 'Luz', 'seasonal' => true])->assertStatus(422);

        $this->artisan('classification:seasonal', ['category' => 'Services', 'state' => 'off', '--concept' => 'Luz'])->assertSuccessful();
        $this->artisan('classification:seasonal', ['category' => 'Nada', 'state' => 'on'])->assertFailed();
        $this->artisan('classification:seasonal', ['category' => 'Services', 'state' => 'quizas', '--concept' => 'Luz'])->assertFailed();
    }

    public function test_the_availability_api_explains_the_seasonal_estimate(): void
    {
        $this->base();
        app(KindRuleService::class)->setSeasonal($this->services(), 'Luz', true);

        $d = $this->getJson('/api/v1/availability?month=2026-09')->assertOk()->json('data');

        $this->assertSame('max_recent', $d['seasonal']['basis']);
        $this->assertSame('300000.00', $d['seasonal']['estimate']['amount']);
        $this->assertSame(['Services › luz'], $d['seasonal']['concepts']);
    }

    // ---------------------------------------------------------------- historial mes a mes

    public function test_history_compares_what_was_available_against_what_was_really_spent(): void
    {
        $this->base();
        IncomeCollection::query()->create(['work_month' => '2026-07', 'currency' => 'USD', 'received_net_minor' => 100_000]);   // USD 1.000, cobrado en agosto

        $rows = app(AvailabilityService::class)->history(3, null, '2026-09-15');

        $this->assertSame(['2026-07', '2026-08', '2026-09'], array_column($rows, 'month'));
        $this->assertSame([false, false, true], array_column($rows, 'partial'));

        $aug = $rows[1];
        $this->assertSame(100_000_000, $aug['income']);
        $this->assertSame([10_000_000, 20_000_000, 30_000_000], [$aug['actual']['committed'], $aug['actual']['essential'], $aug['actual_total']]);
        // $1.000.000 − 10% − $300.000 de gasto real = $600.000
        $this->assertSame(60_000_000, $aug['real_left']);

        $this->assertNull($rows[2]['actual_total']);              // septiembre: sin gastos cargados todavía
        $this->assertNull($rows[2]['real_left']);
    }

    public function test_history_does_not_subtract_installments_twice(): void
    {
        // Las cuotas ya se pagan dentro del pago de la tarjeta, que está en el ledger como gasto: "quedó" no las vuelve a restar.
        $this->base();
        IncomeCollection::query()->create(['work_month' => '2026-07', 'currency' => 'USD', 'received_net_minor' => 100_000]);
        app(\App\Services\Commitments\CommitmentService::class)->create([
            'name' => 'Posadas', 'kind' => 'installment', 'currency' => 'ARS', 'installment_amount' => '50000.00',
            'total_installments' => 12, 'installment_number' => 10, 'anchor_month' => '2026-08',
        ]);

        $aug = app(AvailabilityService::class)->history(3, null, '2026-09-15')[1];

        // Las cuotas no son un gasto aparte en lo real: ya están dentro de lo que se gastó (los pagos de tarjeta del ledger).
        $this->assertSame(60_000_000, $aug['real_left']);
    }

    public function test_history_api_and_validation(): void
    {
        $this->base();

        $d = $this->getJson('/api/v1/availability/history?months=2')->assertOk()->json('data');
        $this->assertCount(2, $d);
        $this->assertArrayHasKey('real_left', $d[0]);

        $this->getJson('/api/v1/availability/history?months=0')->assertStatus(422);
        $this->getJson('/api/v1/availability/history?months=99')->assertStatus(422);
    }

    // ---------------------------------------------------------------- quitar la cotización manual

    public function test_clearing_todays_manual_rate_brings_back_the_official(): void
    {
        FxRate::query()->create(['rate_date' => date('Y-m-d'), 'source' => 'official', 'buy' => 1495, 'sell' => 1545]);
        app(FxRateService::class)->setManual('1550');
        $this->assertSame('manual', app(FxRateService::class)->current()->source);

        $this->deleteJson('/api/v1/fx/manual')->assertNoContent();
        $this->assertSame(['official', '1495.0000'], [app(FxRateService::class)->current()->source, app(FxRateService::class)->current()->buy]);
        $this->deleteJson('/api/v1/fx/manual')->assertNotFound();
    }
}
