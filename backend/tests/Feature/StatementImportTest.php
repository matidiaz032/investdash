<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CardStatement;
use App\Models\CardStatementLine;
use App\Services\Statements\StatementConfirmationService;
use App\Services\Statements\StatementImportService;
use App\Services\Statements\StatementParseException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\StatementFixtures as F;
use Tests\TestCase;

class StatementImportTest extends TestCase
{
    use RefreshDatabase;

    private function import(string $text, string $name = 'resumen.pdf', ?string $sha = null)
    {
        return app(StatementImportService::class)->importText($text, $name, $sha ?? hash('sha256', $text));
    }

    public function test_a_new_statement_is_stored_as_a_proposal_with_its_lines(): void
    {
        $r = $this->import(F::visa());

        $this->assertSame('created', $r->action);
        $s = $r->statement;
        $this->assertSame(['proposed', true, 'visa'], [$s->status, $s->checks_ok, $s->issuer->value]);
        $this->assertSame('2026-08-03', $s->due_on->toDateString());
        $this->assertSame(count($r->parsed->lines), $s->lines()->count());
        $this->assertNull($s->confirmed_at);
    }

    public function test_it_stores_the_extracted_data_but_neither_the_pdf_nor_its_text(): void
    {
        $this->import(F::visa(), 'Visa-Agosto.pdf');

        $row = (array) \DB::table('card_statements')->first();
        $this->assertSame('Visa-Agosto.pdf', $row['source_name']);
        $this->assertSame(64, strlen($row['file_sha256']));
        // Ninguna columna contiene el texto del resumen (traería domicilio y números de cuenta).
        foreach ($row as $value) {
            $this->assertStringNotContainsString('TITULAR DE PRUEBA', (string) $value);
            $this->assertStringNotContainsString('DEBITAREMOS', (string) $value);
        }
    }

    public function test_the_statement_is_linked_to_the_card_account_when_it_exists(): void
    {
        Account::query()->create(['name' => 'Visa crédito']);

        $s = $this->import(F::visa())->statement;

        $this->assertSame('Visa crédito', $s->account->name);
    }

    public function test_importing_the_same_statement_twice_changes_nothing(): void
    {
        $this->import(F::visa());
        $again = $this->import(F::visa());

        $this->assertSame('duplicate', $again->action);
        $this->assertSame(1, CardStatement::query()->count());
        $this->assertSame(count($again->parsed->lines), CardStatementLine::query()->count());
    }

    public function test_the_same_statement_with_a_different_file_name_is_still_a_duplicate(): void
    {
        // Caso real: Visa-Abril.pdf y Visa-Mayo.pdf eran el mismo resumen.
        $this->import(F::visa(), 'Visa-Abril.pdf', 'sha-uno');
        $again = $this->import(F::visa(), 'Visa-Mayo.pdf', 'sha-dos');

        $this->assertSame('duplicate', $again->action);
        $this->assertStringContainsString('Visa-Abril.pdf', $again->message);
        $this->assertSame(1, CardStatement::query()->count());
    }

    public function test_same_issuer_and_closing_with_different_balances_is_a_conflict_and_overwrites_nothing(): void
    {
        $first = $this->import(F::visa())->statement;
        $other = $this->import(F::visa(['taxes' => [['23.07.26', 'IMPUESTO DE SELLOS', 99999]]]));

        $this->assertSame('conflict', $other->action);
        $this->assertSame($first->balance_ars_minor, CardStatement::query()->first()->balance_ars_minor);   // quedó el original
        $this->assertSame(1, CardStatement::query()->count());
    }

    public function test_different_issuers_with_the_same_closing_date_are_different_statements(): void
    {
        $this->import(F::visa(['closing' => '27 Jul 26']));
        $this->import(F::naranja(['closing' => '27/07']));

        $this->assertSame(2, CardStatement::query()->count());
    }

    public function test_an_unrecognised_document_imports_nothing(): void
    {
        try {
            $this->import("Factura de luz\nTotal $ 1.234,00");
            $this->fail('Tenía que rechazarlo.');
        } catch (StatementParseException) {
            $this->assertSame(0, CardStatement::query()->count());
        }
    }

    public function test_failed_integrity_checks_are_recorded_and_flagged(): void
    {
        $s = $this->import(F::visa(['break' => true]))->statement;

        $this->assertFalse($s->checks_ok);
        $this->assertContains(false, array_column($s->checks, 'ok'));
    }

    // ---------------------------------------------------------------- confirmación

    public function test_confirming_turns_the_proposal_into_data(): void
    {
        $s = $this->import(F::visa())->statement;

        app(StatementConfirmationService::class)->confirm($s);

        $this->assertSame('confirmed', $s->refresh()->status);
        $this->assertNotNull($s->confirmed_at);
    }

    public function test_a_statement_with_red_checks_is_not_confirmed_unless_forced(): void
    {
        $s = $this->import(F::visa(['break' => true]))->statement;

        try {
            app(StatementConfirmationService::class)->confirm($s);
            $this->fail('No debería confirmar con controles en rojo.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('controles de integridad', $e->getMessage());
        }
        $this->assertSame('proposed', $s->refresh()->status);

        app(StatementConfirmationService::class)->confirm($s, force: true);
        $this->assertSame('confirmed', $s->refresh()->status);
    }

    public function test_confirming_twice_is_harmless(): void
    {
        $s = $this->import(F::naranja())->statement;
        $svc = app(StatementConfirmationService::class);

        $first = $svc->confirm($s);
        $stamp = $s->refresh()->confirmed_at;
        $second = $svc->confirm($s);

        $this->assertEquals($stamp, $s->refresh()->confirmed_at);                 // no se re-sella
        $this->assertSame(2, $first['commitments']['created']);
        $this->assertSame(0, $second['commitments']['created']);                  // no duplica compromisos
    }
}
