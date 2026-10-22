<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Commitment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommitmentCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function add(array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('commitments:add', $extra + [
            'name' => 'Posadas Refrigeración', 'amount' => '36707.48', 'total' => 12, '--number' => 10, '--month' => '2026-08',
        ]);
    }

    public function test_add_creates_the_commitment_from_the_statement_data(): void
    {
        $this->add()->expectsOutputToContain('2025-11 → 2026-10 · libera desde 2026-11')->assertSuccessful();

        $c = Commitment::query()->firstOrFail();
        $this->assertSame([3670748, 12, 10, '2026-08'], [$c->installment_minor, $c->total_installments, $c->anchor_number, $c->anchor_month]);
    }

    public function test_add_with_a_ref_is_idempotent(): void
    {
        $this->add(['--ref' => 'naranja-x:2026-07:posadas'])->assertSuccessful();
        $this->add(['--ref' => 'naranja-x:2026-07:posadas'])->expectsOutputToContain('no se hizo nada')->assertSuccessful();

        $this->assertSame(1, Commitment::query()->count());
    }

    public function test_add_links_the_account_by_name(): void
    {
        Account::query()->create(['name' => 'Naranja X']);

        $this->add(['--account' => 'Naranja X'])->assertSuccessful();

        $this->assertSame('Naranja X', Commitment::query()->first()->account->name);
    }

    public function test_add_fails_clearly_without_the_anchor_unknown_account_or_incoherent_data(): void
    {
        $this->artisan('commitments:add', ['name' => 'X', 'amount' => '10', 'total' => 3])->expectsOutputToContain('--number y --month')->assertFailed();
        $this->add(['--account' => 'No existe'])->expectsOutputToContain('No existe la cuenta')->assertFailed();
        $this->add(['--number' => 13])->expectsOutputToContain('no existe en un plan de 12')->assertFailed();
        $this->add(['amount' => '1.234'])->assertFailed();
        $this->assertSame(0, Commitment::query()->count());
    }

    public function test_list_shows_remaining_and_what_each_one_frees(): void
    {
        $this->add()->assertSuccessful();

        $this->artisan('commitments:list', ['--as-of' => '2026-09'])
            ->expectsOutputToContain('Referencia: 2026-09')
            ->expectsOutputToContain('desde 2026-11: +36707.48')
            ->expectsOutputToContain('Total que falta pagar en ARS: 73414.96')
            ->assertSuccessful();
    }

    public function test_list_hides_finished_commitments_unless_asked(): void
    {
        $this->add()->assertSuccessful();

        $this->artisan('commitments:list', ['--as-of' => '2027-06'])->doesntExpectOutputToContain('Posadas')->assertSuccessful();
        $this->artisan('commitments:list', ['--as-of' => '2027-06', '--all' => true])->expectsOutputToContain('Posadas')->assertSuccessful();
    }

    public function test_project_prints_the_months_and_the_release_message(): void
    {
        $this->add()->assertSuccessful();

        $this->artisan('commitments:project', ['--from' => '2026-10', '--months' => 3])
            ->expectsOutputToContain('Posadas Refrigeración termina en 2026-10: desde 2026-11 liberás 36707.48 ARS por mes')
            ->assertSuccessful();
    }

    public function test_project_without_commitments_says_so(): void
    {
        $this->artisan('commitments:project')->expectsOutputToContain('No hay compromisos cargados')->assertSuccessful();
    }
}
