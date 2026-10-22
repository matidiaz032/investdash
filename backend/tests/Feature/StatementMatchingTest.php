<?php

namespace Tests\Feature;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Models\CardStatement;
use App\Models\CardStatementLine;
use App\Models\CardStatementPayment;
use App\Models\Transaction;
use App\Services\Statements\PaymentReconciliation;
use App\Services\Statements\StatementConfirmationService;
use App\Services\Statements\StatementImportService;
use App\Services\Statements\StatementLineMatcher;
use App\Services\Statements\StatementPaymentMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\Support\StatementFixtures as F;
use Tests\TestCase;

class StatementMatchingTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    /** Visa por defecto: saldo a pagar de $43.562,74 el 03/08/2026. */
    private function visaStatement(array $o = []): CardStatement
    {
        $text = F::visa($o);

        return app(StatementImportService::class)->importText($text, 'visa.pdf', hash('sha256', $text . json_encode($o)))->statement;
    }

    private function payment(string $date, int $minor, string $desc = 'Visa ARS', string $account = 'Banco provincia Pesos', Currency $cur = Currency::ARS): void
    {
        $this->ledger([[$date, $desc, $minor, $account, 'Cards']], TransactionKind::Expense, $cur);
    }

    private function balance(CardStatement $s): int
    {
        return (int) $s->balance_ars_minor;
    }

    // ---------------------------------------------------------------- pago por saldo

    public function test_an_exact_payment_near_the_due_date_is_matched(): void
    {
        $s = $this->visaStatement();
        $this->payment('2026-08-03', $this->balance($s));

        [$p] = app(StatementPaymentMatcher::class)->match($s);

        $this->assertSame(['matched', 0], [$p->status, $p->difference_minor]);
        $this->assertNotNull($p->transaction_id);
    }

    public function test_a_payment_a_few_days_off_still_matches_but_not_a_month_off(): void
    {
        $s = $this->visaStatement();
        $this->payment('2026-08-06', $this->balance($s));
        $this->assertSame('matched', app(StatementPaymentMatcher::class)->match($s)[0]->status);

        CardStatementPayment::query()->delete();
        Transaction::query()->delete();
        $this->ledger([['2026-07-01', 'previo', 100, 'Prex', 'Comida']]);   // hay ledger ANTES del vencimiento: no es "sin datos"
        $this->payment('2026-09-10', $this->balance($s));
        $this->ledger([['2026-09-30', 'otro', 100, 'Prex', 'Comida']]);   // y DESPUÉS: ya no es "pendiente"
        $this->assertSame('missing', app(StatementPaymentMatcher::class)->match($s)[0]->status);
    }

    public function test_a_payment_for_another_amount_is_a_mismatch_with_its_difference(): void
    {
        $s = $this->visaStatement();
        $this->payment('2026-08-03', $this->balance($s) - 1550000);

        [$p] = app(StatementPaymentMatcher::class)->match($s);

        $this->assertSame(['mismatch', -1550000], [$p->status, $p->difference_minor]);
    }

    public function test_without_any_payment_it_is_missing_once_the_ledger_goes_past_the_due_date(): void
    {
        $s = $this->visaStatement();
        $this->ledger([['2026-07-15', 'antes', 100, 'Prex', 'Comida'], ['2026-09-15', 'despues', 100, 'Prex', 'Comida']]);

        $this->assertSame('missing', app(StatementPaymentMatcher::class)->match($s)[0]->status);
    }

    public function test_it_is_pending_when_the_ledger_does_not_reach_the_due_date_yet(): void
    {
        $s = $this->visaStatement();
        $this->ledger([['2026-07-20', 'algo', 100, 'Prex', 'Comida']]);

        $this->assertSame('pending', app(StatementPaymentMatcher::class)->match($s)[0]->status);
    }

    public function test_before_the_first_ledger_data_it_is_no_data_not_missing(): void
    {
        $s = $this->visaStatement(['closing' => '20 Nov 25', 'due' => '01 Dic 25']);
        $this->ledger([['2026-04-01', 'algo', 100, 'Prex', 'Comida']]);

        $this->assertSame('no_data', app(StatementPaymentMatcher::class)->match($s)[0]->status);
    }

    public function test_one_ledger_payment_cannot_cover_two_statements(): void
    {
        $a = $this->visaStatement();
        $b = $this->visaStatement(['closing' => '23 Ago 26', 'due' => '03 Sep 26', 'previous' => [$this->balance($a), 0], 'payments' => [['05.08.26', $this->balance($a), 'ARS']], 'items' => [['01.08.26', '0001', 'ALGO', null, $this->balance($a)]], 'taxes' => []]);
        $this->assertSame($this->balance($a), $this->balance($b));                // mismo monto a pagar a propósito
        $this->payment('2026-08-03', $this->balance($a));
        $this->ledger([['2026-09-30', 'otro', 100, 'Prex', 'Comida']]);

        $first = app(StatementPaymentMatcher::class)->match($a)[0];
        $second = app(StatementPaymentMatcher::class)->match($b)[0];

        $this->assertSame('matched', $first->status);
        $this->assertNotSame('matched', $second->status);                          // el único pago ya está tomado
    }

    public function test_the_card_hint_in_the_description_prevents_mixing_up_two_cards(): void
    {
        $s = $this->visaStatement();
        $this->payment('2026-08-03', $this->balance($s), 'Mastercard ARS');
        $this->payment('2026-08-04', $this->balance($s), 'Visa ARS');

        $tx = app(StatementPaymentMatcher::class)->match($s)[0]->transaction;

        $this->assertSame('Visa ARS', $tx->description);
    }

    public function test_dollars_are_matched_in_their_own_account_and_currency(): void
    {
        $s = $this->visaStatement(['previous' => [4043380, 506], 'payments' => [['06.07.26', 4043380, 'ARS']], 'closing' => '25 Jun 26', 'due' => '06 Jul 26',
            'items' => [], 'taxes' => []]);
        $this->payment('2026-07-06', 4043380);
        $this->payment('2026-07-06', 506, 'Visa USD', 'Banco provincia USD', Currency::USD);

        $payments = collect(app(StatementPaymentMatcher::class)->match($s))->keyBy(fn ($p) => trim($p->currency));

        $this->assertSame('matched', $payments['USD']->status);
    }

    public function test_matching_again_is_idempotent(): void
    {
        $s = $this->visaStatement();
        $this->payment('2026-08-03', $this->balance($s));

        app(StatementPaymentMatcher::class)->match($s);
        app(StatementPaymentMatcher::class)->match($s);

        $this->assertSame(1, CardStatementPayment::query()->count());
    }

    // ---------------------------------------------------------------- pagos que informa el banco

    public function test_each_payment_line_the_bank_reports_is_linked_to_its_ledger_expense(): void
    {
        $s = $this->visaStatement(['payments' => [['06.07.26', 4043380, 'ARS']]]);
        $this->payment('2026-07-06', 4043380);

        $n = app(StatementLineMatcher::class)->match($s);

        $this->assertSame(1, $n['payments']);
        $line = CardStatementLine::query()->where('kind', 'payment')->first();
        $this->assertNotNull($line->matched_transaction_id);
    }

    public function test_a_split_payment_is_linked_piece_by_piece_and_the_missing_piece_shows_as_a_gap(): void
    {
        $text = F::mastercard(['previous' => [5469445, 0], 'payments' => [['06-May-26', 1610557, 'ARS'], ['12-May-26', 3858888, 'ARS']], 'purchases' => [], 'installments' => [], 'fees' => [], 'closing' => '28-May-26', 'due' => '08-Jun-26']);
        $s = app(StatementImportService::class)->importText($text, 'mc.pdf', 'x')->statement;
        $this->payment('2026-05-11', 1610557, 'Mastercard ARS');           // solo está el primer pago en Budge
        app(StatementConfirmationService::class)->confirm($s);

        $gaps = app(PaymentReconciliation::class)->gaps();

        $this->assertCount(1, $gaps);
        $this->assertSame('38588.88', $gaps[0]['amount']->toDecimalString());
        $this->assertSame('2026-05-12', $gaps[0]['paid_on']);
    }

    public function test_tiny_bank_payments_are_negligible_residues_not_gaps(): void
    {
        $text = F::visa(['payments' => [['06.07.26', 4043380, 'ARS'], ['07.07.26', 53, 'ARS']], 'closing' => '25 Jun 26', 'due' => '06 Jul 26', 'previous' => [4043433, 0]]);
        $s = app(StatementImportService::class)->importText($text, 'v.pdf', 'x')->statement;
        $this->payment('2026-07-06', 4043380);
        app(StatementConfirmationService::class)->confirm($s);

        $this->assertSame([], app(PaymentReconciliation::class)->gaps());    // $0,53 no cuenta
    }

    public function test_payments_before_the_first_ledger_date_are_not_reported_as_gaps(): void
    {
        $s = $this->visaStatement(['payments' => [['06.11.25', 4043380, 'ARS']], 'closing' => '20 Nov 25', 'due' => '01 Dic 25', 'previous' => [4043380, 0]]);
        $this->ledger([['2026-04-01', 'algo', 100, 'Prex', 'Comida']]);
        app(StatementConfirmationService::class)->confirm($s);

        $this->assertSame([], app(PaymentReconciliation::class)->gaps());
    }

    public function test_unconfirmed_statements_do_not_feed_the_reconciliation(): void
    {
        $this->visaStatement();
        $this->ledger([['2026-04-01', 'algo', 100, 'Prex', 'Comida']]);

        $this->assertSame([], app(PaymentReconciliation::class)->bankPayments());
    }

    // ---------------------------------------------------------------- consumos duplicados en el ledger

    public function test_a_statement_purchase_already_loaded_on_the_card_account_is_detected(): void
    {
        // Caso real: "Mercado Libre $66.713,21" cargado en la cuenta Visa crédito y también dentro del pago de la tarjeta.
        $s = $this->visaStatement(['items' => [['30.04.26', '757326K', 'MERPAGO*MERCADOLIBRE', null, 6671321]], 'payments' => [], 'taxes' => [], 'previous' => [0, 0]]);
        $this->ledger([['2026-04-30', 'Mercado Libre', 6671321, 'Visa crédito', 'Entretenimiento']]);

        $n = app(StatementLineMatcher::class)->match($s);

        $this->assertSame(1, $n['purchases']);
        $this->assertNotNull(CardStatementLine::query()->where('description', 'like', '%MERCADOLIBRE%')->value('matched_transaction_id'));
    }

    public function test_a_purchase_is_only_matched_on_the_cards_own_account_and_with_the_same_amount(): void
    {
        $s = $this->visaStatement(['items' => [['30.04.26', '757326K', 'MERPAGO*MERCADOLIBRE', null, 6671321]], 'payments' => [], 'taxes' => [], 'previous' => [0, 0]]);
        $this->ledger([['2026-04-30', 'Mercado Libre', 6671321, 'Prex', 'Entretenimiento']]);          // otra cuenta
        $this->ledger([['2026-04-30', 'Mercado Libre', 6671322, 'Visa crédito', 'Entretenimiento']]);  // otro monto

        $this->assertSame(0, app(StatementLineMatcher::class)->match($s)['purchases']);
    }

    public function test_matching_lines_twice_does_not_double_link_a_ledger_expense(): void
    {
        $s = $this->visaStatement(['items' => [['30.04.26', '757326K', 'MERPAGO*MERCADOLIBRE', null, 6671321]], 'payments' => [], 'taxes' => [], 'previous' => [0, 0]]);
        $this->ledger([['2026-04-30', 'Mercado Libre', 6671321, 'Visa crédito', 'Entretenimiento']]);

        $first = app(StatementLineMatcher::class)->match($s)['purchases'];
        $second = app(StatementLineMatcher::class)->match($s)['purchases'];

        $this->assertSame([1, 0], [$first, $second]);
    }
}
