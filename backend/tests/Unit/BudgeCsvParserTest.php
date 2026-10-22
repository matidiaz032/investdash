<?php

namespace Tests\Unit;

use App\Domain\Budge\BudgeExport;
use App\Domain\Money\Currency;
use App\Services\Budge\BudgeCsvParser;
use App\Services\Ledger\SourceFormatException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BudgeCsvParserTest extends TestCase
{
    /** CSV sintético con la misma estructura que exporta Budge (sin datos reales). */
    public static function sample(array $override = []): string
    {
        $parts = $override + [
            'meta' => "Format version,Period,User ID\n1,01-08-2026..14-10-2026,test-user-id\n",
            'tx' => "\nDate,Payment,Is paid,Amount,Currency,Account,Category,Subcategory,Goal,Description\n" .
                "03-08-2026,Kunn,true,1049.76,USD,PayPal,Salario,,,\n" .
                "03-08-2026,Transfer to Prex (In),true,1120891.20,ARS,Prex,Transfer,,,\n" .
                "03-08-2026,Transfer to Prex (Out),true,-749.76,USD,PayPal,Transfer,,,\n" .
                "05-08-2026,Fruta/Verdura,true,-14538.50,ARS,Prex,Comida,Verduleria,,\n" .
                "26-09-2026,Extra food,false,-21227.40,ARS,Mercado Pago,Comida,Extra food,,\"Maní, chizitos, panchos\"\n",
            'accounts' => "\nAccount,Account Balance,Available Balance,Credit Limit,Currency,Is savings,Description\n" .
                "PayPal,24.99,24.99,0,USD,true,\n" .
                "Visa crédito,-66713.21,189286.79,256000,ARS,false,\n",
            'goals' => "\nGoal,Required sum,Required sum currency,Accumulated sum,Accumulated sum currency,Planned expense date,Category,Subcategory,Description\n" .
                "Fondo de emergencia,3000000,ARS,712000,ARS,09-10-2026,Savings,,\n" .
                "Notebook,1000,USD,0,ARS,19-06-2026,Trabajo,,\"Mejor que la PC, \"\"de escritorio\"\"\"\n",
        ];

        return $parts['meta'] . "\n###\n" . $parts['tx'] . "\n###\n" . $parts['accounts'] . "\n###\n" . $parts['goals'];
    }

    private function parse(?string $raw = null): BudgeExport
    {
        return (new BudgeCsvParser())->parse($raw ?? self::sample());
    }

    public function test_parses_the_four_sections(): void
    {
        $e = $this->parse();

        $this->assertSame('2026-08-01', $e->periodFrom);
        $this->assertSame('2026-10-14', $e->periodTo);
        $this->assertCount(5, $e->rows);
        $this->assertCount(2, $e->accounts);
        $this->assertCount(2, $e->goals);
    }

    public function test_dates_are_converted_from_dd_mm_yyyy(): void
    {
        $this->assertSame('2026-08-03', $this->parse()->rows[0]->date);
        $this->assertSame('2026-09-26', $this->parse()->rows[4]->date);
    }

    public function test_amounts_keep_their_sign_and_currency_without_floats(): void
    {
        $rows = $this->parse()->rows;

        $this->assertSame(104976, $rows[0]->amount->minor);
        $this->assertSame(Currency::USD, $rows[0]->amount->currency);
        $this->assertSame(112089120, $rows[1]->amount->minor);
        $this->assertSame(-1453850, $rows[3]->amount->minor);   // "-14538.50"
    }

    public function test_quoted_fields_with_commas_and_escaped_quotes(): void
    {
        $e = $this->parse();

        $this->assertSame('Maní, chizitos, panchos', $e->rows[4]->description);
        $this->assertSame('Mejor que la PC, "de escritorio"', $e->goals[1]->description);
    }

    public function test_paid_flag_subcategory_and_blank_fields(): void
    {
        $rows = $this->parse()->rows;

        $this->assertTrue($rows[0]->paid);
        $this->assertFalse($rows[4]->paid);
        $this->assertSame('Verduleria', $rows[3]->subcategory);
        $this->assertNull($rows[0]->subcategory);
        $this->assertNull($rows[0]->description);
    }

    public function test_accounts_include_negative_balances_and_credit_limits(): void
    {
        $visa = $this->parse()->accounts[1];

        $this->assertSame('Visa crédito', $visa->name);
        $this->assertSame(-6671321, $visa->balance->minor);
        $this->assertSame(25600000, $visa->creditLimit->minor);
        $this->assertFalse($visa->isSavings);
        $this->assertTrue($this->parse()->accounts[0]->isSavings);
    }

    public function test_goals_can_mix_currencies_between_required_and_accumulated(): void
    {
        $notebook = $this->parse()->goals[1];

        $this->assertSame(Currency::USD, $notebook->required->currency);
        $this->assertSame(Currency::ARS, $notebook->accumulated->currency);
        $this->assertSame('2026-06-19', $notebook->plannedOn);
    }

    public function test_tolerates_windows_line_endings_and_bom(): void
    {
        $raw = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", self::sample());

        $this->assertCount(5, $this->parse($raw)->rows);
    }

    public function test_reads_columns_by_name_so_reordering_is_harmless(): void
    {
        $raw = self::sample(['tx' => "\nAmount,Currency,Date,Is paid,Account,Category,Payment\n-100.5,ARS,05-08-2026,true,Prex,Comida,Pan\n"]);

        $row = $this->parse($raw)->rows[0];
        $this->assertSame('Pan', $row->payment);
        $this->assertSame(-10050, $row->amount->minor);
        $this->assertNull($row->subcategory); // columna opcional ausente
    }

    public function test_does_not_keep_the_user_id(): void
    {
        $this->assertFalse(property_exists(BudgeExport::class, 'userId'));
        $this->assertStringNotContainsString('test-user-id', serialize($this->parse()));
    }

    public function test_an_empty_period_is_valid(): void
    {
        $raw = self::sample(['tx' => "\nDate,Payment,Is paid,Amount,Currency,Account,Category\n"]);

        $this->assertSame([], $this->parse($raw)->rows);
    }

    public function test_unknown_format_version_is_rejected(): void
    {
        $this->expectException(SourceFormatException::class);
        $this->expectExceptionMessage("versión de formato '2'");
        $this->parse(self::sample(['meta' => "Format version,Period,User ID\n2,01-08-2026..14-10-2026,x\n"]));
    }

    public function test_wrong_number_of_sections_is_rejected(): void
    {
        $this->expectException(SourceFormatException::class);
        $this->expectExceptionMessage('4 secciones');
        $this->parse("Format version,Period\n1,01-08-2026..14-10-2026\n");
    }

    public function test_missing_required_column_is_named_in_the_error(): void
    {
        $this->expectException(SourceFormatException::class);
        $this->expectExceptionMessage("falta la columna 'Amount'");
        $this->parse(self::sample(['tx' => "\nDate,Payment,Is paid,Currency,Account,Category\n"]));
    }

    #[DataProvider('badRows')]
    public function test_rejects_invalid_rows_reporting_the_physical_line(string $row, string $fragment, int $line): void
    {
        $tx = "\nDate,Payment,Is paid,Amount,Currency,Account,Category\n{$row}\n";
        try {
            $this->parse(self::sample(['tx' => $tx]));
            $this->fail('Tenía que rechazar la fila.');
        } catch (SourceFormatException $e) {
            $this->assertStringContainsString("Línea {$line}", $e->getMessage());
            $this->assertStringContainsString($fragment, $e->getMessage());
        }
    }

    /** La fila mala es la primera de la sección de transacciones: línea 7 del archivo sintético. */
    public static function badRows(): array
    {
        return [
            'fecha imposible' => ['31-02-2026,Pan,true,-1,ARS,Prex,Comida', 'fecha inválida', 7],
            'fecha en otro formato' => ['2026-08-03,Pan,true,-1,ARS,Prex,Comida', 'dd-mm-aaaa', 7],
            'monto con coma decimal' => ['03-08-2026,Pan,true,"-1,5",ARS,Prex,Comida', 'inválido', 7],
            'monto con 3 decimales' => ['03-08-2026,Pan,true,-1.234,ARS,Prex,Comida', 'decimales', 7],
            'moneda desconocida' => ['03-08-2026,Pan,true,-1,EUR,Prex,Comida', 'moneda', 7],
            'is paid inválido' => ['03-08-2026,Pan,maybe,-1,ARS,Prex,Comida', 'true o false', 7],
            'cuenta vacía' => ['03-08-2026,Pan,true,-1,ARS,,Comida', 'cuenta', 7],
            'columnas de menos' => ['03-08-2026,Pan,true', 'columnas', 7],
        ];
    }

    public function test_invalid_period_is_rejected(): void
    {
        $this->expectException(SourceFormatException::class);
        $this->expectExceptionMessage('período');
        $this->parse(self::sample(['meta' => "Format version,Period,User ID\n1,14-10-2026..01-08-2026,x\n"]));
    }

    public function test_duplicate_account_is_rejected(): void
    {
        $this->expectException(SourceFormatException::class);
        $this->expectExceptionMessage('repetida');
        $this->parse(self::sample(['accounts' => "\nAccount,Account Balance,Available Balance,Credit Limit,Currency,Is savings\nPrex,0,0,0,ARS,false\nprex,0,0,0,ARS,false\n"]));
    }
}
