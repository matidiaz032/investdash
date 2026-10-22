<?php

namespace Tests\Unit;

use App\Domain\Money\Currency;
use App\Domain\Statements\ColumnScanner;
use App\Domain\Statements\StatementDate;
use App\Domain\Statements\StatementLineKind;
use App\Domain\Statements\StatementNumber;
use App\Services\Statements\MastercardParser;
use App\Services\Statements\NaranjaXParser;
use App\Services\Statements\StatementParseException;
use App\Services\Statements\StatementParserRegistry;
use App\Services\Statements\VisaParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StatementFixtures as F;

class StatementParsersTest extends TestCase
{
    // ================================================================ números

    #[DataProvider('numbers')]
    public function test_number_formats_used_by_the_statements(string $raw, ?int $minor): void
    {
        $this->assertSame($minor, StatementNumber::toMinor($raw));
    }

    public static function numbers(): array
    {
        return [
            'con miles' => ['113.022,66', 11302266], 'sin miles' => ['28282,42', 2828242], 'cero' => ['0,00', 0],
            'negativo al final' => ['40.433,80-', -4043380], 'negativo al principio' => ['-8679,34', -867934],
            'con símbolo' => ['$ 1.234,50', 123450], 'casillero vacío' => ['-,--', null], 'millones' => ['1.234.567,89', 123456789],
        ];
    }

    public function test_unreadable_amounts_are_rejected_not_guessed(): void
    {
        foreach (['abc', '12.34', '1,5', '1.2345,67'] as $bad) {
            try {
                StatementNumber::toMinor($bad);
                $this->fail("Tenía que rechazar '{$bad}'");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ================================================================ fechas

    #[DataProvider('dates')]
    public function test_date_formats(string $raw, string $expected): void
    {
        $this->assertSame($expected, StatementDate::parse($raw));
    }

    public static function dates(): array
    {
        return [
            'dd/mm/yy' => ['10/08/26', '2026-08-10'], 'dd.mm.yy' => ['23.07.26', '2026-07-23'], 'dd Mon yy' => ['23 Jul 26', '2026-07-23'],
            'dd-Mon-yy' => ['30-Jul-26', '2026-07-30'], 'agosto abreviado' => ['03 Ago 26', '2026-08-03'], 'setiembre' => ['13-Set-26', '2026-09-13'],
        ];
    }

    public function test_impossible_dates_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        StatementDate::parse('31/02/26');
    }

    public function test_month_names(): void
    {
        $this->assertSame('2026-09', StatementDate::parseMonth('Septiembre/26'));
        $this->assertSame('2027-01', StatementDate::parseMonth('Ene-27'));
    }

    public function test_a_year_less_closing_date_is_placed_before_the_due_date(): void
    {
        $this->assertSame('2026-07-27', StatementDate::withYearBefore(27, 7, '2026-08-10'));
        $this->assertSame('2025-12-27', StatementDate::withYearBefore(27, 12, '2026-01-10'));   // cruza el año
    }

    // ================================================================ columnas por posición

    public function test_columns_are_calibrated_with_the_row_that_has_both_amounts(): void
    {
        $ref = F::visa(); // la fila SALDO ANTERIOR trae pesos y dólares
        $row = collect(explode("\n", $ref))->first(fn ($l) => str_contains($l, 'SALDO ANTERIOR'));
        $scanner = ColumnScanner::calibrate($row);

        $ars = collect(explode("\n", $ref))->first(fn ($l) => str_contains($l, 'KIOSCO'));
        $usd = F::visa(['items' => [['26.06.26', '743267K', 'SERVICIO EN EL EXTERIOR', null, 500, 'USD']], 'taxes' => [], 'payments' => []]);
        $usdRow = collect(explode("\n", $usd))->first(fn ($l) => str_contains($l, 'EXTERIOR'));

        $this->assertSame(Currency::ARS, $scanner->amounts($ars)[0]['currency']);
        $this->assertSame(Currency::USD, $scanner->amounts($usdRow)[0]['currency']);
    }

    public function test_numbers_inside_a_description_are_not_taken_as_amounts(): void
    {
        $ref = collect(explode("\n", F::visa()))->first(fn ($l) => str_contains($l, 'SALDO ANTERIOR'));
        $scanner = ColumnScanner::calibrate($ref);

        // "7395,00" está dentro de la descripción (lejos de las columnas): solo cuenta 147,90.
        $row = F::visa(['items' => [], 'payments' => [], 'taxes' => [['25.06.26', 'IIBB PERCEP-BSAS 2,00%(    7395,00)', 14790]]]);
        $line = collect(explode("\n", $row))->first(fn ($l) => str_contains($l, 'IIBB'));

        $amounts = $scanner->amounts($line);
        $this->assertCount(1, $amounts);
        $this->assertSame(14790, $amounts[0]['minor']);
    }

    // ================================================================ Visa

    public function test_visa_reads_dates_balances_and_lines(): void
    {
        $s = (new VisaParser())->parse(F::visa());

        $this->assertSame(['2026-07-23', '2026-08-03'], [$s->closingOn, $s->dueOn]);
        $this->assertSame(4043380 - 4043380 + 323491 + 1000000 + 43276 + 42827, $s->balanceDue['ARS']);
        $this->assertSame(642600, $s->minimumPaymentArs);
        $this->assertTrue($s->checksPass());
        $this->assertSame('2026-08', $s->dueMonth());
    }

    public function test_visa_classifies_lines_and_keeps_signs(): void
    {
        $s = (new VisaParser())->parse(F::visa());
        $byKind = collect($s->lines)->groupBy(fn ($l) => $l->kind->value);

        $this->assertSame(-4043380, $byKind['payment'][0]->amountMinor);          // el pago resta
        $this->assertCount(1, $byKind['installment']);
        $this->assertSame([24, 24], [$byKind['installment'][0]->installmentNumber, $byKind['installment'][0]->installmentTotal]);
        $this->assertSame('001735*', $byKind['installment'][0]->reference);
        $this->assertSame('2024-08-08', $byKind['installment'][0]->occurredOn);   // fecha de la compra original
        $this->assertCount(1, $byKind['purchase']);
        $this->assertCount(1, $byKind['interest']);
        $this->assertCount(1, $byKind['tax']);
    }

    public function test_visa_dollar_charges_go_to_the_dollar_column(): void
    {
        $s = (new VisaParser())->parse(F::visa([
            'previous' => [0, 0], 'payments' => [],
            'items' => [['15.06.26', '743267K', 'PAYPAL *PATREON MEMBERSH', null, 500, 'USD']], 'taxes' => [],
        ]));

        $this->assertSame(500, $s->balanceDue['USD']);
        $this->assertSame(Currency::USD, $s->lines[1]->currency);
        $this->assertTrue($s->checksPass());
    }

    public function test_visa_detects_a_total_that_does_not_add_up(): void
    {
        $s = (new VisaParser())->parse(F::visa(['break' => true]));

        $this->assertFalse($s->checksPass());
        $failed = collect($s->checks)->filter(fn ($c) => ! $c->ok());
        $this->assertNotEmpty($failed);
        $this->assertSame(12345, $failed->first()->difference() === 0 ? 0 : abs($failed->first()->difference()));
    }

    public function test_visa_without_the_due_line_is_rejected(): void
    {
        $this->expectException(StatementParseException::class);
        (new VisaParser())->parse(str_replace('VENCIMIENTO SALDO', 'OTRO TEXTO', F::visa()));
    }

    // ================================================================ MasterCard

    public function test_mastercard_reads_header_and_both_currencies(): void
    {
        $s = (new MastercardParser())->parse(F::mastercard());

        $this->assertSame(['2026-10-01', '2026-10-13'], [$s->closingOn, $s->dueOn]);
        $this->assertTrue($s->checksPass());
        $this->assertSame(3062000, $s->minimumPaymentArs);
        $this->assertGreaterThan(0, $s->balanceDue['ARS']);
        $this->assertSame(['ARS', 'USD'], array_keys($s->balanceDue));
    }

    public function test_mastercard_strips_the_country_currency_note_and_reads_installments(): void
    {
        $s = (new MastercardParser())->parse(F::mastercard());
        $lines = collect($s->lines);

        $anthropic = $lines->first(fn ($l) => str_contains($l->description, 'ANTHROPIC'));
        $this->assertSame('ANTHROPIC* CLAUD', $anthropic->description);        // sin "(USA,USD, 20,00)"
        $this->assertSame([Currency::USD, 2000], [$anthropic->currency, $anthropic->amountMinor]);

        $plan = $lines->first(fn ($l) => $l->kind === StatementLineKind::Installment);
        $this->assertSame([22, 24, 208333], [$plan->installmentNumber, $plan->installmentTotal, $plan->amountMinor]);
        $this->assertSame('2024-08-08', $plan->occurredOn);
    }

    public function test_mastercard_a_split_payment_shows_up_as_two_payment_lines(): void
    {
        $s = (new MastercardParser())->parse(F::mastercard([
            'previous' => [5469445, 0],
            'payments' => [['06-May-26', 1610557, 'ARS'], ['12-May-26', 3858888, 'ARS']],
            'purchases' => [], 'installments' => [], 'fees' => [],
        ]));

        $payments = collect($s->lines)->where('kind', StatementLineKind::Payment);
        $this->assertCount(2, $payments);
        $this->assertSame(-5469445, $payments->sum('amountMinor'));   // juntos cancelan la deuda anterior
        $this->assertSame(0, $s->balanceDue['ARS']);
        $this->assertTrue($s->checksPass());
    }

    public function test_mastercard_detects_a_broken_balance(): void
    {
        $this->assertFalse((new MastercardParser())->parse(F::mastercard(['break' => true]))->checksPass());
    }

    public function test_mastercard_without_the_consolidated_block_is_rejected(): void
    {
        $this->expectException(StatementParseException::class);
        (new MastercardParser())->parse(str_replace('RESUMEN CONSOLIDADO', 'OTRA COSA', F::mastercard()));
    }

    // ================================================================ Naranja X

    public function test_naranja_reads_total_due_date_and_installments(): void
    {
        $s = (new NaranjaXParser())->parse(F::naranja());

        $this->assertSame(['2026-07-27', '2026-08-10'], [$s->closingOn, $s->dueOn]);
        $this->assertTrue($s->checksPass());
        $plans = $s->installmentLines();
        $this->assertCount(2, $plans);
        $this->assertSame([10, 12], [$plans[0]->installmentNumber, $plans[0]->installmentTotal]);
        $this->assertSame('2025-10-06', $plans[0]->occurredOn);
    }

    public function test_naranja_a_single_payment_is_not_an_installment_plan(): void
    {
        $s = (new NaranjaXParser())->parse(F::naranja());
        $hbo = collect($s->lines)->first(fn ($l) => str_contains($l->description, 'hbomax'));

        $this->assertSame(StatementLineKind::Purchase, $hbo->kind);   // la columna dice "01" = pago único
        $this->assertNull($hbo->installmentTotal);
    }

    public function test_naranja_reads_fees_and_taxes(): void
    {
        $s = (new NaranjaXParser())->parse(F::naranja());
        $kinds = collect($s->lines)->groupBy(fn ($l) => $l->kind->value);

        $this->assertCount(1, $kinds['fee']);
        $this->assertCount(2, $kinds['tax']);
        $this->assertStringContainsString('IVA', $kinds['tax'][0]->description);
    }

    public function test_naranja_validates_the_banks_future_installments_against_its_own_plans(): void
    {
        // Es el control más fuerte: el cronograma del BANCO coincide con lo que proyecta el modelo de ancla.
        $s = (new NaranjaXParser())->parse(F::naranja());

        $future = collect($s->checks)->filter(fn ($c) => str_starts_with($c->name, 'Cuotas futuras'));
        $this->assertCount(4, $future);
        $this->assertTrue($s->checksPass());
        $this->assertSame('2026-09', array_key_first($s->futureInstallments));
    }

    public function test_naranja_flags_a_future_schedule_that_does_not_match_the_plans(): void
    {
        $s = (new NaranjaXParser())->parse(F::naranja(['brokenFuture' => true]));

        $this->assertFalse($s->checksPass());
        $this->assertStringContainsString('Cuotas futuras de 2026-09', collect($s->checks)->first(fn ($c) => ! $c->ok())->name);
    }

    public function test_naranja_tolerates_the_banks_cents_rounding(): void
    {
        // El resumen real difiere $0,11 en octubre: está dentro de la tolerancia de $1 por mes.
        $future = [1 => 5550248, 2 => 5550237];
        $s = (new NaranjaXParser())->parse(F::naranja(['future' => $future]));

        $this->assertTrue($s->checksPass());
    }

    public function test_naranja_detects_a_total_that_does_not_add_up(): void
    {
        $this->assertFalse((new NaranjaXParser())->parse(F::naranja(['break' => true]))->checksPass());
    }

    public function test_naranja_lists_what_was_paid_of_the_previous_statement(): void
    {
        $payments = collect((new NaranjaXParser())->parse(F::naranja())->lines)->where('kind', StatementLineKind::Payment);

        $this->assertSame(-32444675, $payments->first()->amountMinor);
        $this->assertSame('2026-07-10', $payments->first()->occurredOn);
    }

    // ================================================================ detección

    public function test_the_registry_picks_the_right_parser_for_each_issuer(): void
    {
        $reg = new StatementParserRegistry([new NaranjaXParser(), new VisaParser(), new MastercardParser()]);

        $this->assertSame('naranja_x', $reg->parse(F::naranja())->issuer->value);
        $this->assertSame('visa', $reg->parse(F::visa())->issuer->value);
        $this->assertSame('mastercard', $reg->parse(F::mastercard())->issuer->value);
    }

    public function test_an_unknown_document_is_refused_with_a_clear_message(): void
    {
        $reg = new StatementParserRegistry([new NaranjaXParser(), new VisaParser(), new MastercardParser()]);

        $this->expectException(StatementParseException::class);
        $this->expectExceptionMessage('No reconozco este resumen');
        $reg->parse("Factura de luz\nTotal a pagar $ 1.234,00\n");
    }
}
