<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Domain\Ledger\TransactionKind;
use App\Models\CardStatement;
use App\Models\Category;
use App\Models\FxRate;
use App\Models\IncomeCollection;
use App\Models\KindRule;
use App\Services\Availability\AvailabilityService;
use App\Services\Classification\KindRuleService;
use App\Services\Classification\LevelInference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class ExpenseLevelsTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private function setUpLedger(): void
    {
        $this->ledger([
            ['2026-07-10', 'Luz', 10_000_000, 'Brubank', 'Services'], ['2026-08-10', 'Luz', 10_000_000, 'Brubank', 'Services'], ['2026-09-10', 'Luz', 20_000_000, 'Brubank', 'Services'],
            ['2026-07-12', 'Super', 30_000_000, 'Prex', 'Supermercado'], ['2026-08-12', 'Super', 30_000_000, 'Prex', 'Supermercado'], ['2026-09-12', 'Super', 60_000_000, 'Prex', 'Supermercado'],
            ['2026-08-15', 'Hamburguesa', 5_000_000, 'Prex', 'Extra food'], ['2026-09-15', 'Hamburguesa', 10_000_000, 'Prex', 'Extra food'],
            ['2026-09-20', 'Materiales', 8_000_000, 'Efectivo', 'Casa'],
            ['2026-09-21', 'Pago Naranja', 99_000_000, 'Naranja X', 'Cards'],
        ]);
        // El ledger llega a fin de septiembre (si no, septiembre es un mes incompleto y no sirve de base).
        $this->ledger([['2026-09-30', 'Cierre de ledger', 1, 'Prex', 'Salario']], TransactionKind::Income);

        $rules = app(KindRuleService::class);
        foreach (['Services' => ExpenseKind::Committed, 'Supermercado' => ExpenseKind::Essential, 'Extra food' => ExpenseKind::Discretionary, 'Casa' => ExpenseKind::Occasional, 'Cards' => ExpenseKind::Committed] as $cat => $kind) {
            $rules->set(Category::query()->where('name', $cat)->firstOrFail(), $kind);
        }
        IncomeCollection::query()->create(['work_month' => '2026-09', 'currency' => 'USD', 'received_net_minor' => 100_000]);
        FxRate::query()->create(['rate_date' => '2026-10-22', 'source' => 'manual', 'buy' => 1000, 'sell' => 1000]);
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int} comprometido, esencial, ocasional, gustos, libre, queda */
    private function levels(int $basis): array
    {
        $a = app(AvailabilityService::class)->forMonth('2026-10', '1000', '2026-10-05', $basis)['availability'];

        return [$a->committed, $a->essential, $a->occasional, $a->discretionary, $a->available, $a->leftNormal];
    }

    public function test_the_previous_month_basis_uses_only_last_month(): void
    {
        $this->setUpLedger();

        // septiembre: luz 200k, super 600k, casa 80k, gustos 100k (el pago de la tarjeta NO entra en los niveles)
        $this->assertSame([20_000_000, 60_000_000, 8_000_000, 10_000_000], array_slice($this->levels(AvailabilityService::BASIS_PREVIOUS), 0, 4));
    }

    public function test_the_average_basis_uses_the_last_three_months_with_data(): void
    {
        $this->setUpLedger();

        // Meses con datos: sep, ago, jul. Luz (100+100+200)/3, super (300+300+600)/3, casa 80/3, gustos (0+50+100)/3.
        [$committed, $essential, $occasional, $discretionary] = $this->levels(AvailabilityService::BASIS_AVERAGE);

        $this->assertSame([13_333_333, 40_000_000, 2_666_667, 5_000_000], [$committed, $essential, $occasional, $discretionary]);
    }

    public function test_the_two_bases_give_different_free_amounts(): void
    {
        $this->setUpLedger();

        $this->assertNotSame($this->levels(1)[4], $this->levels(3)[4]);
    }

    public function test_treats_and_occasional_are_not_subtracted_from_the_free_amount(): void
    {
        $this->setUpLedger();

        [, , $occasional, $treats, $free, $left] = $this->levels(AvailabilityService::BASIS_PREVIOUS);

        $this->assertSame($free - $occasional - $treats, $left);
        $this->assertSame(18_000_000, $free - $left);
    }

    public function test_moving_a_concept_to_treats_takes_it_out_of_the_essentials_and_raises_the_free_amount(): void
    {
        $this->setUpLedger();
        $before = $this->levels(1);
        app(KindRuleService::class)->set(Category::query()->where('name', 'Supermercado')->firstOrFail(), ExpenseKind::Discretionary, 'Super');

        $after = $this->levels(1);

        $this->assertSame(0, $after[1]);                                 // ya no es esencial
        $this->assertSame($before[3] + 60_000_000, $after[3]);           // pasó a gustos
        $this->assertGreaterThan($before[4], $after[4]);                 // y el libre sube: los gustos no se restan
    }

    public function test_card_dues_come_from_the_statement_of_each_issuer_and_fall_back_to_its_installments(): void
    {
        $this->setUpLedger();
        CardStatement::query()->create([
            'issuer' => 'visa', 'closing_on' => '2026-10-20', 'due_on' => '2026-11-03', 'status' => 'confirmed', 'checks_ok' => true,
            'balance_ars_minor' => 50_000_000, 'balance_usd_minor' => 1_000, 'checks' => [], 'file_sha256' => str_repeat('a', 64),
            'source_name' => 'v.pdf', 'parsed_at' => now(),
        ]);

        $r = app(AvailabilityService::class)->forMonth('2026-11', '1000', '2026-10-25', 3);

        $this->assertSame(['statement', 51_000_000], [$r['cards']['by_issuer']['visa']['source'], $r['cards']['by_issuer']['visa']['amount_minor']]);   // $500.000 + USD 10 × 1.000
        $this->assertSame('commitments', $r['cards']['by_issuer']['mastercard']['source']);
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'resumen de') && str_contains($w, 'MasterCard')));
        $this->assertFalse(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'resumen de') && str_contains($w, 'Visa,')));
    }

    public function test_a_proposed_statement_does_not_count_until_it_is_confirmed(): void
    {
        $this->setUpLedger();
        CardStatement::query()->create([
            'issuer' => 'visa', 'closing_on' => '2026-10-20', 'due_on' => '2026-11-03', 'status' => 'proposed', 'checks_ok' => true,
            'balance_ars_minor' => 50_000_000, 'balance_usd_minor' => 0, 'checks' => [], 'file_sha256' => str_repeat('b', 64),
            'source_name' => 'v.pdf', 'parsed_at' => now(),
        ]);

        $this->assertSame(0, app(AvailabilityService::class)->forMonth('2026-11', '1000', '2026-10-25', 3)['cards']['total_minor']);
    }

    public function test_an_incomplete_month_is_not_used_as_a_base(): void
    {
        $this->setUpLedger();
        $this->ledger([['2026-10-13', 'Super', 1_000, 'Prex', 'Supermercado']]);          // el export llega solo hasta el 13/10

        $r = app(AvailabilityService::class)->forMonth('2026-11', '1000', '2026-10-25', 1);

        $this->assertSame(['2026-09'], $r['history']['months_used']);
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'incompleto')));
    }

    public function test_the_api_serves_both_bases_and_the_levels_with_examples(): void
    {
        $this->setUpLedger();

        $prev = $this->getJson('/api/v1/availability?month=2026-10&usd_ars=1000&basis=previous')->assertOk()->json('data');
        $avg = $this->getJson('/api/v1/availability?month=2026-10&usd_ars=1000&basis=average')->assertOk()->json('data');
        $this->assertSame(['previous', 'average'], [$prev['basis'], $avg['basis']]);
        $this->assertNotSame($prev['available']['amount'], $avg['available']['amount']);
        $this->getJson('/api/v1/availability?basis=otro')->assertStatus(422);

        $levels = $this->getJson('/api/v1/classification/levels')->assertOk()->json('data');
        $this->assertSame(['committed', 'essential', 'occasional', 'discretionary', 'excluded'], array_column($levels, 'key'));
        foreach ($levels as $l) {
            $this->assertNotEmpty($l['examples']);
            $this->assertNotSame('', $l['description']);
        }
    }

    public function test_infer_levels_assigns_levels_by_usage_and_is_idempotent(): void
    {
        $this->ledger([['2026-09-10', 'Asado', 1_000, 'Prex', 'Comida'], ['2026-09-11', 'Pan', 1_000, 'Prex', 'Comida'], ['2026-09-12', 'Hamburguesa', 1_000, 'Prex', 'Extra food']]);

        $this->artisan('classification:infer-levels', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, KindRule::query()->count());

        $this->artisan('classification:infer-levels')->assertSuccessful();
        $level = fn (string $cat, string $concept = '') => KindRule::query()->where('category_id', Category::query()->where('name', $cat)->value('id'))->where('concept_key', $concept)->first()?->kind;
        $this->assertSame(ExpenseKind::Essential, $level('Comida'));
        $this->assertSame(ExpenseKind::Discretionary, $level('Comida', 'asado'));       // el gusto dentro de una categoría esencial
        $this->assertSame(ExpenseKind::Discretionary, $level('Extra food'));

        $count = KindRule::query()->count();
        $this->artisan('classification:infer-levels')->assertSuccessful();
        $this->assertSame($count, KindRule::query()->count());
    }

    public function test_the_inference_keeps_the_seasonal_flag(): void
    {
        $this->ledger([['2026-09-10', 'Luz', 1_000, 'Brubank', 'Services']]);
        $rules = app(KindRuleService::class);
        $services = Category::query()->where('name', 'Services')->firstOrFail();
        $rules->set($services, ExpenseKind::Essential, 'Luz');            // arranca en otro nivel: la inferencia lo pasa a comprometido
        $rules->set($services, ExpenseKind::Committed, 'Luz');
        $rules->setSeasonal($services, 'Luz', true);
        $rules->set($services, ExpenseKind::Occasional, 'Luz');           // pierde el nivel comprometido pero la bandera sigue guardada

        app(LevelInference::class)->apply($rules);

        $rule = KindRule::query()->where('concept_key', 'luz')->firstOrFail();
        $this->assertSame(ExpenseKind::Committed, $rule->kind);
        $this->assertTrue((bool) $rule->seasonal);
    }
}
