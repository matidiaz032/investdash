<?php

namespace Tests\Feature;

use App\Models\Commitment;
use App\Services\Commitments\CommitmentProjector;
use InvalidArgumentException;
use Tests\TestCase;

/** Sin base de datos: los Commitment se arman en memoria y el proyector solo usa su plan. */
class CommitmentProjectorTest extends TestCase
{
    private function commitment(int $id, string $name, int $minor, int $total, int $number, string $month, string $cur = 'ARS'): Commitment
    {
        return (new Commitment())->forceFill([
            'id' => $id, 'name' => $name, 'kind' => 'installment', 'currency' => $cur, 'installment_minor' => $minor,
            'total_installments' => $total, 'anchor_number' => $number, 'anchor_month' => $month,
        ]);
    }

    /** Las 3 compras en cuotas del resumen de Naranja X (cierre 27/07/26, vence 10/08/26). */
    private function naranja(): array
    {
        return [
            $this->commitment(1, 'Posadas Refrigeración', 3670748, 12, 10, '2026-08'),
            $this->commitment(2, 'Bulonera Posadas', 3967805, 12, 10, '2026-08'),
            $this->commitment(3, 'Anyway', 1879500, 12, 8, '2026-08'),
        ];
    }

    /** @return array<string, int> mes => total en unidad menor (se compara en enteros, nunca en floats) */
    private function totals(array $rows): array
    {
        return array_column($rows, 'total_minor', 'month');
    }

    public function test_it_reproduces_the_statements_own_future_installments_schedule(): void
    {
        $p = (new CommitmentProjector())->project($this->naranja(), '2026-09', 5);
        $t = $this->totals($p->months['ARS']);

        // Resumen de Naranja X, "Cuotas futuras": sep $95.180,53 · oct $95.180,42 · nov $18.795 · dic $18.795 · ene $0.
        // La diferencia de $0,11 en octubre es redondeo del propio resumen; el resto coincide al centavo.
        $this->assertSame(9518053, $t['2026-09']);
        $this->assertSame(9518053, $t['2026-10']);
        $this->assertSame(1879500, $t['2026-11']);
        $this->assertSame(1879500, $t['2026-12']);
        $this->assertSame(0, $t['2027-01']);
    }

    public function test_each_month_lists_which_installment_of_which_commitment_is_due(): void
    {
        $p = (new CommitmentProjector())->project($this->naranja(), '2026-09', 4);

        $sep = $p->months['ARS'][0];
        $this->assertSame(3, $sep['count']);
        $this->assertContains('Anyway', array_column($sep['installments'], 'name'));
        $anyway = collect($sep['installments'])->firstWhere('name', 'Anyway');
        $this->assertSame([9, 12], [$anyway['number'], $anyway['of']]);

        $this->assertSame(1, $p->months['ARS'][2]['count']);   // noviembre: solo queda Anyway
    }

    public function test_releases_say_when_each_commitment_frees_money(): void
    {
        $p = (new CommitmentProjector())->project($this->naranja(), '2026-10', 6);

        $byName = collect($p->releases['ARS'])->keyBy('name');
        $this->assertSame('2026-11', $byName['Posadas Refrigeración']['free_from_month']);
        $this->assertSame('2026-11', $byName['Bulonera Posadas']['free_from_month']);
        $this->assertSame('2027-01', $byName['Anyway']['free_from_month']);
        $this->assertSame(1879500, $byName['Anyway']['freed_minor']);
        // Orden cronológico: lo que se libera primero, primero.
        $ars = $p->releases['ARS'];
        $this->assertSame('2027-01', $ars[array_key_last($ars)]['free_from_month']);
    }

    public function test_the_two_commitments_ending_in_october_free_seventy_six_thousand_together(): void
    {
        $p = (new CommitmentProjector())->project($this->naranja(), '2026-10', 6);

        $nov = collect($p->releases['ARS'])->where('free_from_month', '2026-11')->sum('freed_minor');
        $this->assertSame(7638553, $nov);   // $36.707,48 + $39.678,05
    }

    public function test_a_commitment_that_ended_before_the_horizon_is_not_a_release_event(): void
    {
        $p = (new CommitmentProjector())->project($this->naranja(), '2027-03', 3);

        // Hay compromisos en pesos, pero todos terminaron: se muestran los meses en cero (no se omite la moneda).
        $this->assertSame([0, 0, 0], array_column($p->months['ARS'], 'total_minor'));
        $this->assertSame([], $p->releases);              // y no hay eventos de liberación: ya ocurrieron antes
    }

    public function test_every_month_of_the_horizon_is_present_even_with_no_installments(): void
    {
        $p = (new CommitmentProjector())->project([$this->commitment(1, 'Corto', 1000, 2, 1, '2026-10')], '2026-10', 6);

        $this->assertCount(6, $p->months['ARS']);
        $this->assertSame([1000, 1000, 0, 0, 0, 0], array_column($p->months['ARS'], 'total_minor'));
    }

    public function test_currencies_are_never_mixed(): void
    {
        $p = (new CommitmentProjector())->project([
            $this->commitment(1, 'En pesos', 100000, 3, 1, '2026-10'),
            $this->commitment(2, 'En dólares', 5000, 3, 1, '2026-10', 'USD'),
        ], '2026-10', 3);

        $this->assertSame(100000, $p->months['ARS'][0]['total_minor']);
        $this->assertSame(5000, $p->months['USD'][0]['total_minor']);
    }

    public function test_a_commitment_starting_later_appears_only_from_its_first_month(): void
    {
        $p = (new CommitmentProjector())->project([$this->commitment(1, 'Futuro', 1000, 3, 1, '2027-01')], '2026-11', 5);

        $this->assertSame([0, 0, 1000, 1000, 1000], array_column($p->months['ARS'], 'total_minor'));
    }

    public function test_no_commitments_gives_an_empty_projection(): void
    {
        $p = (new CommitmentProjector())->project([], '2026-10', 3);

        $this->assertSame([], $p->months);
    }

    public function test_horizon_limits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CommitmentProjector())->project([], '2026-10', 61);
    }
}
