<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Commitment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommitmentApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/commitments';

    private function payload(array $override = []): array
    {
        return $override + [
            'name' => 'Posadas Refrigeración', 'kind' => 'installment', 'currency' => 'ARS',
            'installment_amount' => '36707.48', 'total_installments' => 12, 'installment_number' => 10, 'anchor_month' => '2026-08',
        ];
    }

    private function create(array $override = []): array
    {
        return $this->postJson(self::API, $this->payload($override))->assertCreated()->json('data');
    }

    // --- alta

    public function test_creates_a_commitment_and_returns_what_is_deduced_from_the_anchor(): void
    {
        $d = $this->create();

        $this->assertSame('2025-11', $d['start_month']);
        $this->assertSame('2026-10', $d['end_month']);
        $this->assertSame('2026-11', $d['frees_from']);
        $this->assertSame(['amount' => '36707.48', 'currency' => 'ARS'], $d['installment']);
        $this->assertSame(['amount' => '440489.76', 'currency' => 'ARS'], $d['total_cost']);
        $this->assertDatabaseHas('commitments', ['name' => 'Posadas Refrigeración', 'installment_minor' => 3670748, 'anchor_number' => 10]);
    }

    public function test_optional_fields_are_accepted(): void
    {
        $acc = Account::query()->create(['name' => 'Naranja X']);

        $d = $this->create(['account_id' => $acc->id, 'notes' => 'Resumen cierre 27/07/26', 'external_ref' => 'naranja-x:2026-07:posadas']);

        $this->assertSame('Naranja X', $d['account']['name']);
        $this->assertSame('naranja-x:2026-07:posadas', $d['external_ref']);
    }

    public function test_field_validation(): void
    {
        $this->postJson(self::API, [])->assertStatus(422)->assertJsonValidationErrors(['name', 'kind', 'currency', 'installment_amount', 'total_installments', 'installment_number', 'anchor_month']);

        foreach ([
            'kind' => 'regalo', 'currency' => 'EUR', 'installment_amount' => '1.234', 'total_installments' => 0,
            'installment_number' => 0, 'anchor_month' => '2026-13', 'account_id' => 999,
        ] as $field => $bad) {
            $this->postJson(self::API, $this->payload([$field => $bad]))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, Commitment::query()->count());
    }

    public function test_cross_field_incoherence_is_a_422_with_a_readable_message_not_a_500(): void
    {
        $this->postJson(self::API, $this->payload(['installment_number' => 13]))
            ->assertStatus(422)->assertJsonPath('message', 'La cuota 13 no existe en un plan de 12.');
        $this->postJson(self::API, $this->payload(['cancelled_from' => '2026-08']))
            ->assertStatus(422);
        $this->assertSame(0, Commitment::query()->count());
    }

    public function test_external_ref_must_be_unique(): void
    {
        $this->create(['external_ref' => 'ref-1']);

        $this->postJson(self::API, $this->payload(['name' => 'Otro', 'external_ref' => 'ref-1']))->assertStatus(422)->assertJsonValidationErrors('external_ref');
    }

    // --- modificación

    public function test_update_is_partial_and_everything_deduced_is_recomputed(): void
    {
        $id = $this->create()['id'];

        $d = $this->putJson(self::API . "/{$id}", ['cancelled_from' => '2026-10'])->assertOk()->json('data');

        $this->assertSame('2026-09', $d['end_month']);          // pagó la última por adelantado
        $this->assertTrue($d['cancelled_early']);
        $this->assertSame('Posadas Refrigeración', $d['name']); // lo que no se mandó queda igual
    }

    public function test_update_validates_the_final_result_not_just_the_field_sent(): void
    {
        $id = $this->create()['id'];

        // Bajar el total a 5 deja al ancla (cuota 10) fuera del plan: incoherente.
        $this->putJson(self::API . "/{$id}", ['total_installments' => 5])->assertStatus(422);
        $this->assertSame(12, Commitment::query()->find($id)->total_installments);   // no se guardó nada
    }

    public function test_update_can_change_the_amount_using_the_stored_currency(): void
    {
        $id = $this->create()['id'];

        $d = $this->putJson(self::API . "/{$id}", ['installment_amount' => '40000'])->assertOk()->json('data');

        $this->assertSame('40000.00', $d['installment']['amount']);
        $this->assertSame('ARS', $d['installment']['currency']);
    }

    public function test_update_can_clear_an_optional_field_with_null(): void
    {
        $id = $this->create(['cancelled_from' => '2026-10', 'notes' => 'algo'])['id'];

        $d = $this->putJson(self::API . "/{$id}", ['cancelled_from' => null, 'notes' => null])->assertOk()->json('data');

        $this->assertNull($d['cancelled_from']);
        $this->assertSame('2026-10', $d['end_month']);
    }

    public function test_update_keeps_its_own_external_ref_valid(): void
    {
        $id = $this->create(['external_ref' => 'ref-1'])['id'];

        $this->putJson(self::API . "/{$id}", ['external_ref' => 'ref-1', 'name' => 'Nuevo nombre'])->assertOk();
    }

    public function test_updating_or_deleting_an_unknown_commitment_is_a_json_404(): void
    {
        $this->putJson(self::API . '/999', ['name' => 'x'])->assertNotFound()->assertJsonStructure(['message']);
        $this->deleteJson(self::API . '/999')->assertNotFound();
    }

    public function test_delete(): void
    {
        $id = $this->create()['id'];

        $this->deleteJson(self::API . "/{$id}")->assertNoContent();
        $this->assertSame(0, Commitment::query()->count());
    }

    // --- listado

    public function test_listing_computes_paid_and_remaining_as_of_a_reference_month(): void
    {
        $this->create();

        $row = $this->getJson(self::API . '?as_of=2026-09')->assertOk()->json('data.0');

        $this->assertSame(['active', 10, 2, 11], [$row['state'], $row['paid'], $row['remaining'], $row['current_installment']]);
        $this->assertSame('73414.96', $row['remaining_total']['amount']);
    }

    public function test_include_current_changes_whether_this_months_installment_counts_as_pending(): void
    {
        $this->create();

        $with = $this->getJson(self::API . '?as_of=2026-10&include_current=1')->json('data.0.remaining');
        $without = $this->getJson(self::API . '?as_of=2026-10&include_current=0')->json('data.0.remaining');

        $this->assertSame([1, 0], [$with, $without]);
    }

    public function test_listing_can_filter_by_state_and_sorts_by_end_month(): void
    {
        $this->create(['name' => 'Termina primero']);                                               // fin 2026-10
        $this->create(['name' => 'Termina último', 'installment_number' => 1, 'anchor_month' => '2026-10']); // fin 2027-09
        $this->create(['name' => 'Ya terminó', 'installment_number' => 12, 'anchor_month' => '2026-01']);   // fin 2026-01

        $all = collect($this->getJson(self::API . '?as_of=2026-10')->json('data'));
        $this->assertSame(['Ya terminó', 'Termina primero', 'Termina último'], $all->pluck('name')->all());

        $active = collect($this->getJson(self::API . '?as_of=2026-10&state=active')->json('data'));
        $this->assertSame(['Termina primero', 'Termina último'], $active->pluck('name')->all());
        $this->assertSame(['Ya terminó'], collect($this->getJson(self::API . '?as_of=2026-10&state=finished')->json('data'))->pluck('name')->all());
    }

    public function test_listing_validates_its_filters(): void
    {
        $this->getJson(self::API . '?as_of=2026-13')->assertStatus(422)->assertJsonValidationErrors('as_of');
        $this->getJson(self::API . '?state=raro')->assertStatus(422)->assertJsonValidationErrors('state');
    }

    // --- proyección

    public function test_projection_endpoint_is_not_swallowed_by_the_id_route(): void
    {
        $this->create();

        $this->getJson(self::API . '/projection?from=2026-09&months=3')->assertOk()->assertJsonPath('data.from', '2026-09');
    }

    public function test_projection_returns_monthly_totals_and_the_release_events(): void
    {
        $this->create();
        $this->create(['name' => 'Anyway', 'installment_amount' => '18795', 'installment_number' => 8]);

        $d = $this->getJson(self::API . '/projection?from=2026-10&months=4')->assertOk()->json('data');

        $oct = $d['by_currency']['ARS'][0];
        $this->assertSame('2026-10', $oct['month']);
        $this->assertSame(['amount' => '55502.48', 'currency' => 'ARS'], $oct['total']);   // 36.707,48 + 18.795
        $this->assertSame('18795.00', $d['by_currency']['ARS'][1]['total']['amount']);        // noviembre: solo Anyway
        $first = $d['releases']['ARS'][0];
        $this->assertSame(['Posadas Refrigeración', '2026-11', '36707.48'], [$first['name'], $first['free_from_month'], $first['freed']['amount']]);
    }

    public function test_projection_validation(): void
    {
        $this->getJson(self::API . '/projection?months=61')->assertStatus(422)->assertJsonValidationErrors('months');
        $this->getJson(self::API . '/projection?from=2026-13')->assertStatus(422)->assertJsonValidationErrors('from');
    }

    // --- seguridad

    public function test_commitments_are_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson(self::API, $this->payload())->assertForbidden();
        $this->assertSame(0, Commitment::query()->count());
    }
}
