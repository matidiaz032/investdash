<?php

namespace Tests\Unit;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Services\Ledger\NotionBootstrapParser;
use App\Services\Ledger\SourceFormatException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotionBootstrapParserTest extends TestCase
{
    private const HEADER = "#batch|1|2026-10-14 histórico Budge\n#batch|2|2026-10-14 Budge 01-08 al 14-10\n";

    private function parse(string $body): array
    {
        return (new NotionBootstrapParser())->parse(self::HEADER . $body);
    }

    public function test_groups_rows_by_batch_and_derives_the_export_date_from_the_label(): void
    {
        $batches = $this->parse(
            "2026-04-01¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1\n" .
            "2026-08-03¦I¦USD¦1049.76¦PayPal¦Salario¦Kunn¦¦0¦2\n" .
            "2026-08-04¦G¦ARS¦5000¦Prex¦Comida¦Queso¦¦0¦2\n"
        );

        $this->assertCount(2, $batches);
        $this->assertSame('2026-10-14', $batches[0]['meta']->exportedOn);
        $this->assertSame('notion_bootstrap', $batches[0]['meta']->source);
        $this->assertCount(1, $batches[0]['rows']);
        $this->assertCount(2, $batches[1]['rows']);
    }

    public function test_parses_amounts_without_floats_and_keeps_the_original_currency(): void
    {
        $rows = $this->parse("2026-08-03¦I¦USD¦1049.76¦PayPal¦Salario¦Kunn¦¦0¦2\n")[0]['rows'];

        $this->assertSame(TransactionKind::Income, $rows[0]->kind);
        $this->assertSame(Currency::USD, $rows[0]->amount->currency);
        $this->assertSame(104976, $rows[0]->amount->minor);
    }

    public function test_note_and_pending_are_optional_fields(): void
    {
        $rows = $this->parse(
            "2026-06-22¦G¦ARS¦40656.17¦Prex¦Trabajo¦Monotributo¦A revisar¦1¦1\n" .
            "2026-06-23¦G¦ARS¦100¦Prex¦Comida¦Pan¦¦0¦1\n"
        )[0]['rows'];

        $this->assertTrue($rows[0]->pending);
        $this->assertSame('A revisar', $rows[0]->note);
        $this->assertFalse($rows[1]->pending);
        $this->assertNull($rows[1]->note);
    }

    public function test_content_hash_does_not_depend_on_row_order(): void
    {
        $a = "2026-04-01¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1\n2026-04-02¦G¦ARS¦4500¦Efectivo¦Moto¦Nafta¦¦0¦1\n";
        $b = "2026-04-02¦G¦ARS¦4500¦Efectivo¦Moto¦Nafta¦¦0¦1\n2026-04-01¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1\n";

        $this->assertSame($this->parse($a)[0]['meta']->contentSha256, $this->parse($b)[0]['meta']->contentSha256);
    }

    public function test_content_hash_changes_when_a_row_changes(): void
    {
        $a = "2026-04-01¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1\n";
        $b = "2026-04-01¦G¦ARS¦4201¦Efectivo¦Comida¦Pan¦¦0¦1\n";

        $this->assertNotSame($this->parse($a)[0]['meta']->contentSha256, $this->parse($b)[0]['meta']->contentSha256);
    }

    #[DataProvider('invalidRows')]
    public function test_rejects_malformed_rows_with_the_line_number(string $row, string $expectedFragment): void
    {
        try {
            $this->parse($row . "\n");
            $this->fail('Tenía que rechazar la fila.');
        } catch (SourceFormatException $e) {
            $this->assertStringContainsString('Línea 3', $e->getMessage()); // 2 de cabecera + la fila
            $this->assertStringContainsString($expectedFragment, $e->getMessage());
        }
    }

    public static function invalidRows(): array
    {
        return [
            'columnas de menos' => ["2026-04-01¦G¦ARS¦4200¦Efectivo", 'columnas'],
            'fecha imposible' => ["2026-02-30¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1", 'fecha'],
            'tipo desconocido' => ["2026-04-01¦X¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1", 'tipo'],
            'moneda no soportada' => ["2026-04-01¦G¦EUR¦4200¦Efectivo¦Comida¦Pan¦¦0¦1", 'moneda'],
            'monto con coma' => ["2026-04-01¦G¦ARS¦4200,5¦Efectivo¦Comida¦Pan¦¦0¦1", 'Monto inválido'],
            'monto con 3 decimales' => ["2026-04-01¦G¦ARS¦4200.123¦Efectivo¦Comida¦Pan¦¦0¦1", 'decimales'],
            'monto cero' => ["2026-04-01¦G¦ARS¦0¦Efectivo¦Comida¦Pan¦¦0¦1", 'positivo'],
            'sin cuenta' => ["2026-04-01¦G¦ARS¦100¦¦Comida¦Pan¦¦0¦1", 'obligatorias'],
            'lote no declarado' => ["2026-04-01¦G¦ARS¦100¦Prex¦Comida¦Pan¦¦0¦9", 'no está declarado'],
        ];
    }

    public function test_batch_label_must_start_with_an_export_date(): void
    {
        $this->expectException(SourceFormatException::class);
        (new NotionBootstrapParser())->parse("#batch|1|histórico sin fecha\n2026-04-01¦G¦ARS¦100¦Prex¦Comida¦Pan¦¦0¦1\n");
    }
}
