<?php

namespace Tests\Feature;

use App\Models\CardStatement;
use App\Models\Commitment;
use App\Services\Statements\PdfTextExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\Support\FakePdfTextExtractor;
use Tests\Support\StatementFixtures as F;
use Tests\TestCase;

class StatementCommandsTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function pdf(string $name = 'Visa-Agosto.pdf'): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('stmt') . '-' . $name;
        file_put_contents($path, 'contenido de prueba');
        $this->tmp[] = $path;

        return $path;
    }

    private function fake(string|\Throwable $text): void
    {
        $this->app->bind(PdfTextExtractor::class, fn () => new FakePdfTextExtractor($text));
    }

    public function test_import_reads_a_file_and_leaves_a_proposal(): void
    {
        $this->fake(F::visa());

        $this->artisan('statements:import', ['files' => [$this->pdf()]])->expectsOutputToContain('created')->assertSuccessful();

        $this->assertSame('proposed', CardStatement::query()->firstOrFail()->status);
    }

    public function test_import_is_idempotent_and_reports_the_duplicate(): void
    {
        $this->fake(F::visa());
        $file = $this->pdf();

        $this->artisan('statements:import', ['files' => [$file]])->assertSuccessful();
        $this->artisan('statements:import', ['files' => [$file]])->expectsOutputToContain('duplicate')->assertSuccessful();

        $this->assertSame(1, CardStatement::query()->count());
    }

    public function test_confirm_clean_confirms_only_the_statements_that_pass_every_check(): void
    {
        $this->fake(F::naranja());
        $this->artisan('statements:import', ['files' => [$this->pdf('n.pdf')], '--confirm-clean' => true])->expectsOutputToContain('Confirmado')->assertSuccessful();
        $this->assertSame(2, Commitment::query()->count());

        $this->fake(F::visa(['break' => true]));
        $this->artisan('statements:import', ['files' => [$this->pdf('v.pdf')], '--confirm-clean' => true])->expectsOutputToContain('REVISAR')->assertSuccessful();

        $this->assertSame(['confirmed', 'proposed'], CardStatement::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_a_file_that_fails_to_extract_is_reported_and_the_command_fails(): void
    {
        $this->app->bind(PdfTextExtractor::class, fn () => FakePdfTextExtractor::failing('el PDF pide contraseña.'));

        $this->artisan('statements:import', ['files' => [$this->pdf()]])->expectsOutputToContain('ERROR')->assertFailed();
        $this->assertSame(0, CardStatement::query()->count());
    }

    public function test_it_does_not_walk_folders_only_reads_what_it_is_told(): void
    {
        $this->fake(F::visa());

        $this->artisan('statements:import', ['files' => [sys_get_temp_dir() . '/no-hay-nada-*.pdf']])->expectsOutputToContain('Sin coincidencias')->assertSuccessful();
        $this->assertSame(0, CardStatement::query()->count());
    }

    public function test_list_show_and_confirm(): void
    {
        $this->fake(F::naranja());
        $this->artisan('statements:import', ['files' => [$this->pdf('n.pdf')]])->assertSuccessful();
        $id = CardStatement::query()->value('id');

        $this->artisan('statements:list')->expectsOutputToContain('Naranja X')->assertSuccessful();
        $this->artisan('statements:show', ['id' => $id])->expectsOutputToContain('POSADAS REFRIGERACION')->assertSuccessful();
        $this->artisan('statements:confirm', ['id' => $id])->assertSuccessful();

        $this->assertSame('confirmed', CardStatement::query()->find($id)->status);
        $this->artisan('statements:show', ['id' => 999])->assertFailed();
        $this->artisan('statements:confirm')->assertFailed();
    }

    public function test_confirm_refuses_red_checks_without_force(): void
    {
        $this->fake(F::visa(['break' => true]));
        $this->artisan('statements:import', ['files' => [$this->pdf()]])->assertSuccessful();
        $id = CardStatement::query()->value('id');

        $this->artisan('statements:confirm', ['id' => $id])->assertFailed();
        $this->artisan('statements:confirm', ['id' => $id, '--force' => true])->assertSuccessful();
    }

    public function test_rematch_picks_up_ledger_data_imported_later(): void
    {
        $this->ledger([['2026-07-01', 'previo', 100, 'Prex', 'Comida']]);
        $this->fake(F::visa());
        $this->artisan('statements:import', ['files' => [$this->pdf()], '--confirm-clean' => true])->assertSuccessful();
        $this->assertSame('pending', CardStatement::query()->first()->payments()->first()->status);

        $balance = (int) CardStatement::query()->value('balance_ars_minor');
        $this->ledger([['2026-08-03', 'Visa ARS', $balance, 'Banco provincia Pesos', 'Cards']]);
        $this->artisan('statements:rematch')->expectsOutputToContain('cambiaron de estado: 1')->assertSuccessful();

        $this->assertSame('matched', CardStatement::query()->first()->payments()->first()->status);
    }
}
