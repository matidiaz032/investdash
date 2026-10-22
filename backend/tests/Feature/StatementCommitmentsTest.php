<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CardStatement;
use App\Models\Commitment;
use App\Services\Commitments\CommitmentService;
use App\Services\Statements\CommitmentsFromStatements;
use App\Services\Statements\StatementImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StatementFixtures as F;
use Tests\TestCase;

class StatementCommitmentsTest extends TestCase
{
    use RefreshDatabase;

    private function naranja(array $o = []): CardStatement
    {
        $text = F::naranja($o);

        return app(StatementImportService::class)->importText($text, 'n.pdf', hash('sha256', $text))->statement;
    }

    private function sync(CardStatement $s): array
    {
        return app(CommitmentsFromStatements::class)->sync($s);
    }

    public function test_installment_lines_become_commitments_anchored_on_the_due_month(): void
    {
        Account::query()->create(['name' => 'Naranja X']);

        $r = $this->sync($this->naranja());

        $this->assertSame(2, $r['created']);
        $c = Commitment::query()->where('name', 'POSADAS REFRIGERACION')->firstOrFail();
        $this->assertSame([10, 12, '2026-08'], [$c->anchor_number, $c->total_installments, $c->anchor_month]);
        $this->assertSame('2025-11', $c->plan()->startMonth());     // la compra de octubre de 2025: 1.ª cuota en noviembre
        $this->assertSame('2026-10', $c->plan()->endMonth());
        $this->assertSame('Naranja X', $c->account->name);
        $this->assertSame('36707.48', $c->plan()->installment->toDecimalString());
    }

    public function test_single_payments_and_fees_do_not_become_commitments(): void
    {
        $this->sync($this->naranja());

        $this->assertSame(2, Commitment::query()->count());          // las 2 compras en cuotas; ni HBO ni la comisión
    }

    public function test_syncing_twice_does_not_duplicate(): void
    {
        $s = $this->naranja();
        $this->sync($s);
        $second = $this->sync($s);

        $this->assertSame([0, 2], [$second['created'], $second['existing']]);
        $this->assertSame(2, Commitment::query()->count());
    }

    public function test_the_next_statement_recognises_the_same_plan_instead_of_creating_another(): void
    {
        $this->sync($this->naranja());                                                                  // cuota 10/12, vence agosto
        $next = $this->naranja([
            'due' => '10/09/26', 'closing' => '27/08',
            'plans' => [['06/10/25', 'POSADAS REFRIGERACION', '11/12', 3670748], ['01/12/25', 'ANYWAY', '09/12', 1879500]],
        ]);

        $r = $this->sync($next);

        $this->assertSame([0, 2, []], [$r['created'], $r['existing'], $r['warnings']]);   // misma compra: mismo plan, y la numeración es coherente
        $this->assertSame(2, Commitment::query()->count());
    }

    public function test_statements_loaded_out_of_order_converge_on_the_same_plan(): void
    {
        $this->sync($this->naranja(['due' => '10/09/26', 'closing' => '27/08', 'plans' => [['06/10/25', 'POSADAS REFRIGERACION', '11/12', 3670748]], 'singles' => []]));
        $r = $this->sync($this->naranja(['due' => '10/07/26', 'closing' => '27/06', 'plans' => [['06/10/25', 'POSADAS REFRIGERACION', '09/12', 3670748]], 'singles' => []]));

        $this->assertSame([0, 1, []], [$r['created'], $r['existing'], $r['warnings']]);
    }

    public function test_an_inconsistent_numbering_is_reported_not_silently_accepted(): void
    {
        $this->sync($this->naranja());
        $next = $this->naranja([
            'due' => '10/09/26', 'closing' => '27/08',
            'plans' => [['06/10/25', 'POSADAS REFRIGERACION', '07/12', 3670748]],   // debería ser la 11/12
            'singles' => [],
        ]);

        $r = $this->sync($next);

        $this->assertCount(1, $r['warnings']);
        $this->assertStringContainsString('esperaba la 11', $r['warnings'][0]);
    }

    public function test_a_commitment_loaded_by_hand_is_adopted_instead_of_duplicated(): void
    {
        // El mismo plan que ya se había cargado a mano con otra referencia.
        app(CommitmentService::class)->create([
            'name' => 'Posadas Refrigeración', 'kind' => 'installment', 'currency' => 'ARS', 'installment_amount' => '36707.48',
            'total_installments' => 12, 'installment_number' => 10, 'anchor_month' => '2026-08', 'external_ref' => 'naranja-x:2026-07:posadas',
        ]);

        $r = $this->sync($this->naranja());

        $this->assertSame([1, 1], [$r['created'], $r['existing']]);   // solo Anyway es nuevo
        $this->assertSame(2, Commitment::query()->count());
        $this->assertStringStartsWith('stmt:naranja_x:', Commitment::query()->where('name', 'Posadas Refrigeración')->value('external_ref'));
    }

    public function test_a_different_amount_is_not_adopted_as_the_same_plan(): void
    {
        app(CommitmentService::class)->create([
            'name' => 'Posadas Refrigeración', 'kind' => 'installment', 'currency' => 'ARS', 'installment_amount' => '99999.00',
            'total_installments' => 12, 'installment_number' => 10, 'anchor_month' => '2026-08',
        ]);

        $r = $this->sync($this->naranja());

        $this->assertSame(2, $r['created']);
        $this->assertSame(3, Commitment::query()->count());
    }

    public function test_visa_installments_use_the_voucher_as_identity(): void
    {
        $text = F::visa();
        $s = app(StatementImportService::class)->importText($text, 'v.pdf', 'x')->statement;

        $this->sync($s);

        $c = Commitment::query()->firstOrFail();
        $this->assertSame('stmt:visa:2024-08-08:001735*:24', $c->external_ref);
        $this->assertSame([24, 24], [$c->anchor_number, $c->total_installments]);
        $this->assertSame('2026-08', $c->plan()->endMonth());
        $this->assertSame('finished', $c->plan()->stateAsOf('2026-09'));
    }

    public function test_the_future_schedule_of_the_bank_is_reproduced_by_the_created_commitments(): void
    {
        // Cierra el círculo: lo que informa el banco como "Cuotas futuras" es lo que proyectan los compromisos.
        $s = $this->naranja();
        $this->sync($s);

        $projected = app(\App\Services\Commitments\CommitmentProjector::class)->project(Commitment::query()->get(), '2026-09', 4);
        $byMonth = array_column($projected->months['ARS'], 'total_minor', 'month');

        foreach ($s->future_installments as $month => $listed) {
            $this->assertEqualsWithDelta($listed, $byMonth[$month] ?? 0, 100, "Mes {$month}");
        }
    }
}
