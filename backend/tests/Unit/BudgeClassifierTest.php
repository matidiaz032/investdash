<?php

namespace Tests\Unit;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Services\Budge\BudgeClassifier;
use App\Services\Budge\BudgeCsvParser;
use PHPUnit\Framework\TestCase;

class BudgeClassifierTest extends TestCase
{
    private const HEADER = 'Date,Payment,Is paid,Amount,Currency,Account,Category,Subcategory,Goal,Description';

    private function classify(string $rows)
    {
        $raw = BudgeCsvParserTest::sample(['tx' => "\n" . self::HEADER . "\n" . $rows]);

        return (new BudgeClassifier())->classify((new BudgeCsvParser())->parse($raw));
    }

    public function test_both_transfer_legs_are_excluded_even_across_currencies(): void
    {
        // USD que salen de PayPal y ARS que entran a Prex: los montos NO coinciden y igual son un par.
        $c = $this->classify(
            "03-08-2026,Transfer to Prex (In),true,1120891.20,ARS,Prex,Transfer,,,\n" .
            "03-08-2026,Transfer to Prex (Out),true,-749.76,USD,PayPal,Transfer,,,\n"
        );

        $this->assertSame([], $c->transactions);
        $this->assertSame(2, $c->transfers);
        $this->assertSame([], $c->warnings);
    }

    public function test_expense_and_income_are_told_apart_by_sign_and_stored_positive(): void
    {
        $c = $this->classify(
            "03-08-2026,Kunn,true,1049.76,USD,PayPal,Salario,,,\n" .
            "03-08-2026,Pan,true,-1500,ARS,Prex,Comida,,,\n"
        );

        $this->assertSame(TransactionKind::Income, $c->transactions[0]->kind);
        $this->assertSame(104976, $c->transactions[0]->amount->minor);
        $this->assertSame(Currency::USD, $c->transactions[0]->amount->currency);
        $this->assertSame(TransactionKind::Expense, $c->transactions[1]->kind);
        $this->assertSame(150000, $c->transactions[1]->amount->minor);
    }

    public function test_note_combines_subcategory_and_description_and_unpaid_means_pending(): void
    {
        $c = $this->classify('26-09-2026,Extra food chango mas,false,-21227.40,ARS,Mercado Pago,Comida,Extra food,,"Maní, chizitos"' . "\n");

        $this->assertSame('Extra food | Maní, chizitos', $c->transactions[0]->note);
        $this->assertTrue($c->transactions[0]->pending);
    }

    public function test_missing_payment_falls_back_to_the_category(): void
    {
        $c = $this->classify("03-08-2026,,true,-100,ARS,Prex,Comida,,,\n");

        $this->assertSame('Comida', $c->transactions[0]->description);
    }

    public function test_unbalanced_transfer_legs_produce_a_warning_but_are_still_excluded(): void
    {
        $c = $this->classify("09-09-2026,Transfer to Naranja X (In),true,151443,ARS,Naranja X,Transfer,,,\n");

        $this->assertSame(1, $c->transfers);
        $this->assertCount(1, $c->warnings);
        $this->assertStringContainsString('desbalanceadas', $c->warnings[0]);
        $this->assertStringContainsString('Naranja X', $c->warnings[0]);
    }

    public function test_two_transfers_to_the_same_place_on_the_same_day_balance_out(): void
    {
        $c = $this->classify(
            "03-08-2026,Transfer to Banco provincia Pesos (In),true,43562.74,ARS,Banco provincia Pesos,Transfer,,,\n" .
            "03-08-2026,Transfer to Banco provincia Pesos (Out),true,-43562.74,ARS,Prex,Transfer,,,\n" .
            "03-08-2026,Transfer to Banco provincia Pesos (Out),true,-32000,ARS,Prex,Transfer,,,\n" .
            "03-08-2026,Transfer to Banco provincia Pesos (In),true,32000,ARS,Banco provincia Pesos,Transfer,,,\n"
        );

        $this->assertSame(4, $c->transfers);
        $this->assertSame([], $c->warnings);
    }

    public function test_transfer_looking_row_with_another_category_is_imported_with_a_warning(): void
    {
        $c = $this->classify("03-08-2026,Transfer to Mamá (Out),true,-5000,ARS,Prex,Préstamos,,,\n");

        $this->assertCount(1, $c->transactions);
        $this->assertSame(0, $c->transfers);
        $this->assertStringContainsString('parece una transferencia', $c->warnings[0]);
    }

    public function test_zero_amount_rows_are_skipped_with_a_warning(): void
    {
        $c = $this->classify("03-08-2026,Ajuste,true,0,ARS,Prex,Otro,,,\n");

        $this->assertSame([], $c->transactions);
        $this->assertStringContainsString('monto cero', $c->warnings[0]);
    }
}
