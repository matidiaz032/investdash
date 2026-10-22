<?php

namespace Tests\Unit;

use App\Domain\Budge\ConversionExtractor;
use App\Domain\Budge\FxConversion;
use App\Services\Budge\BudgeCsvParser;
use PHPUnit\Framework\TestCase;

class ConversionExtractorTest extends TestCase
{
    /** @param  list<string>  $rows  filas "fecha,descripción,pagado,monto,moneda,cuenta,categoría,,," */
    private function extract(array $rows): array
    {
        $tx = "\nDate,Payment,Is paid,Amount,Currency,Account,Category,Subcategory,Goal,Description\n" . implode("\n", $rows) . "\n";
        $export = (new BudgeCsvParser())->parse(BudgeCsvParserTest::sample(['tx' => $tx]));

        return (new ConversionExtractor())->extract($export);
    }

    public function test_a_paypal_to_prex_transfer_gives_the_rate_that_was_really_applied(): void
    {
        $r = $this->extract([
            '03-08-2026,Transfer to Prex (In),true,1120891.20,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-749.76,USD,PayPal,Transfer,,,',
        ]);

        $this->assertCount(1, $r['conversions']);
        $c = $r['conversions'][0];
        $this->assertSame(['2026-08-03', 'PayPal', 'Prex', '1495.0000', FxConversion::SELL_USD], [$c->date, $c->fromAccount, $c->toAccount, $c->rate(), $c->direction()]);
        $this->assertSame([], $r['warnings']);
    }

    public function test_buying_dollars_is_the_opposite_direction(): void
    {
        $r = $this->extract([
            '25-08-2026,Transfer to Balanz USD (Out),true,-80000,ARS,Prex,Transfer,,,',
            '25-08-2026,Transfer to Balanz USD (In),true,50,USD,Balanz USD,Transfer,,,',
        ]);

        $this->assertSame([FxConversion::BUY_USD, '1600.0000'], [$r['conversions'][0]->direction(), $r['conversions'][0]->rate()]);
    }

    public function test_same_currency_transfers_are_not_conversions(): void
    {
        $r = $this->extract([
            '03-08-2026,Transfer to Prex (In),true,32000,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-32000,ARS,Mercado Pago,Transfer,,,',
        ]);

        $this->assertSame([], $r['conversions']);
        $this->assertSame([], $r['warnings']);
    }

    public function test_a_conversion_next_to_a_normal_transfer_to_the_same_destination_is_still_found(): void
    {
        $r = $this->extract([
            '03-08-2026,Transfer to Prex (In),true,1120891.20,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-749.76,USD,PayPal,Transfer,,,',
            '03-08-2026,Transfer to Prex (In),true,5000,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-5000,ARS,Mercado Pago,Transfer,,,',
        ]);

        $this->assertCount(1, $r['conversions']);
        $this->assertSame('1495.0000', $r['conversions'][0]->rate());
    }

    public function test_two_conversions_the_same_day_to_the_same_place_are_not_guessed(): void
    {
        $r = $this->extract([
            '03-08-2026,Transfer to Prex (In),true,150000,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (In),true,300000,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-100,USD,PayPal,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-200,USD,PayPal,Transfer,,,',
        ]);

        $this->assertSame([], $r['conversions']);
        $this->assertCount(1, $r['warnings']);
        $this->assertStringContainsString('sin emparejar', $r['warnings'][0]);
    }

    public function test_a_typo_between_same_currency_legs_is_ignored_without_noise(): void
    {
        $r = $this->extract([
            '03-08-2026,Transfer to Prex (In),true,151443,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-151433,ARS,Mercado Pago,Transfer,,,',
        ]);

        $this->assertSame([[], []], [$r['conversions'], $r['warnings']]);
    }

    public function test_an_implausible_rate_is_dropped_with_a_warning(): void
    {
        $r = $this->extract([
            '03-08-2026,Transfer to Prex (In),true,150,ARS,Prex,Transfer,,,',         // 150 ARS por 100 USD = 1,5
            '03-08-2026,Transfer to Prex (Out),true,-100,USD,PayPal,Transfer,,,',
        ]);

        $this->assertSame([], $r['conversions']);
        $this->assertStringContainsString('fuera de rango', $r['warnings'][0]);
    }

    public function test_rows_that_are_not_transfers_are_ignored(): void
    {
        $r = $this->extract(['03-08-2026,Kunn,true,1049.76,USD,PayPal,Salario,,,']);

        $this->assertSame([[], []], [$r['conversions'], $r['warnings']]);
    }

    public function test_the_fingerprint_identifies_the_conversion_not_the_file(): void
    {
        $rows = [
            '03-08-2026,Transfer to Prex (In),true,1120891.20,ARS,Prex,Transfer,,,',
            '03-08-2026,Transfer to Prex (Out),true,-749.76,USD,PayPal,Transfer,,,',
        ];

        $this->assertSame($this->extract($rows)['conversions'][0]->fingerprint(), $this->extract(array_reverse($rows))['conversions'][0]->fingerprint());
    }
}
