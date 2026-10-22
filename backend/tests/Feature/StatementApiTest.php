<?php

namespace Tests\Feature;

use App\Domain\Ledger\TransactionKind;
use App\Models\CardStatement;
use App\Models\Commitment;
use App\Services\Statements\PdfTextExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsLedger;
use Tests\Support\FakePdfTextExtractor;
use Tests\Support\StatementFixtures as F;
use Tests\TestCase;

class StatementApiTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const API = '/api/v1/statements';

    private function fakeText(string|\Throwable $text): void
    {
        $this->app->bind(PdfTextExtractor::class, fn () => new FakePdfTextExtractor($text));
    }

    private function upload(string $name = 'Visa-Agosto.pdf')
    {
        return $this->post(self::API, ['file' => UploadedFile::fake()->create($name, 10, 'application/pdf')], ['Accept' => 'application/json']);
    }

    // ---------------------------------------------------------------- subida

    public function test_uploading_a_pdf_stores_a_proposal_and_returns_it(): void
    {
        $this->fakeText(F::visa());

        $res = $this->upload()->assertCreated();

        $this->assertSame('created', $res->json('meta.action'));
        $this->assertSame(['visa', 'proposed', true], [$res->json('data.issuer'), $res->json('data.status'), $res->json('data.checks_ok')]);
        $this->assertSame('Visa-Agosto.pdf', $res->json('data.source_name'));            // el nombre ORIGINAL, no el temporal
        $this->assertSame('ARS', $res->json('data.balance.ARS.currency'));
        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $res->json('data.balance.ARS.amount'));   // decimal string, no float
    }

    public function test_uploading_the_same_statement_again_is_a_200_duplicate(): void
    {
        $this->fakeText(F::visa());
        $this->upload('Visa-Abril.pdf')->assertCreated();

        $this->upload('Visa-Mayo.pdf')->assertOk()->assertJsonPath('meta.action', 'duplicate');
        $this->assertSame(1, CardStatement::query()->count());
    }

    public function test_upload_validation(): void
    {
        $this->post(self::API, [], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('file');
        $this->post(self::API, ['file' => UploadedFile::fake()->create('nota.txt', 5, 'text/plain')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_extraction_and_parsing_errors_are_a_readable_422_not_a_500(): void
    {
        $this->app->bind(PdfTextExtractor::class, fn () => FakePdfTextExtractor::failing('el PDF pide contraseña.'));
        $this->upload()->assertStatus(422)->assertJsonPath('message', 'el PDF pide contraseña.');

        $this->fakeText("Factura de luz\nTotal $ 10,00");
        $this->upload()->assertStatus(422);
        $this->assertSame(0, CardStatement::query()->count());
    }

    // ---------------------------------------------------------------- consulta

    public function test_list_and_filters(): void
    {
        foreach ([F::visa(), F::naranja(), F::mastercard()] as $text) {
            $this->fakeText($text);
            $this->upload()->assertCreated();
        }

        $this->assertCount(3, $this->getJson(self::API)->json('data'));
        $this->assertCount(1, $this->getJson(self::API . '?issuer=naranja_x')->json('data'));
        $this->assertCount(0, $this->getJson(self::API . '?status=confirmed')->json('data'));
        $this->getJson(self::API . '?issuer=amex')->assertStatus(422);
    }

    public function test_detail_has_lines_checks_and_future_installments(): void
    {
        $this->fakeText(F::naranja());
        $id = $this->upload('NaranjaX-Agosto.pdf')->json('data.id');

        $d = $this->getJson(self::API . "/{$id}")->assertOk()->json('data');

        $this->assertNotEmpty($d['lines']);
        $installment = collect($d['lines'])->firstWhere('kind', 'installment');
        $this->assertSame(['number' => 10, 'of' => 12], $installment['installment']);
        $this->assertTrue(collect($d['checks'])->every(fn ($c) => $c['ok']));
        $this->assertArrayHasKey('2026-09', $d['future_installments']);
        $this->getJson(self::API . '/999')->assertNotFound();
    }

    // ---------------------------------------------------------------- confirmación

    public function test_confirming_returns_the_links_and_creates_the_commitments(): void
    {
        $this->fakeText(F::naranja());
        $id = $this->upload()->json('data.id');

        $res = $this->postJson(self::API . "/{$id}/confirm")->assertOk();

        $this->assertSame('confirmed', $res->json('data.status'));
        $this->assertSame(2, $res->json('meta.commitments.created'));
        $this->assertSame(2, Commitment::query()->count());
        $this->assertSame(0, $this->postJson(self::API . "/{$id}/confirm")->json('meta.commitments.created'));   // idempotente
    }

    public function test_a_statement_with_red_checks_needs_force(): void
    {
        $this->fakeText(F::visa(['break' => true]));
        $id = $this->upload()->json('data.id');

        $this->postJson(self::API . "/{$id}/confirm")->assertStatus(422);
        $this->assertNotEmpty($this->getJson(self::API . "/{$id}")->json('data.failed_checks'));
        $this->postJson(self::API . "/{$id}/confirm", ['force' => true])->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_confirming_links_the_payment_from_the_ledger(): void
    {
        $this->ledger([['2026-07-01', 'previo', 100, 'Prex', 'Comida']]);
        $this->fakeText(F::visa());
        $id = $this->upload()->json('data.id');
        $balance = CardStatement::query()->find($id)->balance_ars_minor;
        $this->ledger([['2026-08-03', 'Visa ARS', (int) $balance, 'Banco provincia Pesos', 'Cards']]);

        $s = $this->postJson(self::API . "/{$id}/confirm")->json('data');

        $this->assertSame('matched', $s['payments'][0]['status']);
        $this->assertSame('Visa ARS', $s['payments'][0]['transaction']['description']);
    }

    public function test_delete(): void
    {
        $this->fakeText(F::visa());
        $id = $this->upload()->json('data.id');

        $this->deleteJson(self::API . "/{$id}")->assertNoContent();
        $this->assertSame(0, CardStatement::query()->count());
        $this->assertSame(0, \DB::table('card_statement_lines')->count());      // en cascada
        $this->deleteJson(self::API . "/{$id}")->assertNotFound();
    }

    // ---------------------------------------------------------------- conciliación

    public function test_reconciliation_lists_bank_payments_missing_in_the_ledger(): void
    {
        $this->ledger([['2026-04-01', 'previo', 100, 'Prex', 'Comida']]);
        $this->fakeText(F::mastercard(['previous' => [5469445, 0], 'payments' => [['06-May-26', 1610557, 'ARS'], ['12-May-26', 3858888, 'ARS']],
            'purchases' => [], 'installments' => [], 'fees' => [], 'closing' => '28-May-26', 'due' => '08-Jun-26']));
        $id = $this->upload()->json('data.id');
        $this->ledger([['2026-05-11', 'Mastercard ARS', 1610557, 'Banco provincia Pesos', 'Cards']]);
        $this->postJson(self::API . "/{$id}/confirm")->assertOk();

        $d = $this->getJson(self::API . '/reconciliation')->assertOk()->json('data');

        $this->assertCount(2, $d['payments']);
        $this->assertCount(1, $d['unrecorded']);
        $this->assertSame(['amount' => '38588.88', 'currency' => 'ARS'], $d['unrecorded'][0]['amount']);
        $this->assertFalse($d['unrecorded'][0]['in_ledger']);
    }

    public function test_the_reconciliation_route_is_not_swallowed_by_the_id_route(): void
    {
        $this->getJson(self::API . '/reconciliation')->assertOk();
    }

    // ---------------------------------------------------------------- seguridad

    public function test_statements_are_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post(self::API, ['file' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertForbidden();
    }
}
