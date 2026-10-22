<?php

namespace Tests\Feature;

use App\Models\CardStatement;
use App\Services\Reports\SpendingReport;
use App\Services\Statements\StatementConfirmationService;
use App\Services\Statements\StatementImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\Support\StatementFixtures as F;
use Tests\TestCase;

/**
 * Caso real: Mercado Libre $66.713,21 está cargado en la cuenta de la tarjeta Y adentro del pago de la tarjeta.
 * Visa: Mercado Libre 66.713,21 + kiosco 1.000,00 + intereses 500,00 = pago de $68.213,21 el 03/08/2026.
 */
class SpendingReportCardsTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const PAID = 6821321;

    private function statement(): CardStatement
    {
        $text = F::visa([
            'items' => [['30.04.26', '757326K', 'MERPAGO*MERCADOLIBRE', null, 6671321], ['02.05.26', '000001', 'KIOSCO', null, 100000]],
            'payments' => [], 'previous' => [0, 0], 'taxes' => [['23.07.26', 'INTERESES FINANCIACION', 50000]],
        ]);

        return app(StatementImportService::class)->importText($text, 'v.pdf', hash('sha256', $text))->statement;
    }

    private function loadLedger(): void
    {
        $this->ledger([['2026-04-30', 'Mercado Libre', 6671321, 'Visa crédito', 'Entretenimiento']]);
        $this->ledger([['2026-08-03', 'Visa ARS', self::PAID, 'Banco provincia Pesos', 'Cards']]);
    }

    private function counted(string $month): int
    {
        return app(SpendingReport::class)->forMonth($month)->budgetExpense('ARS');
    }

    public function test_without_a_statement_the_payment_counts_in_full_and_is_reported_as_possible_double_count(): void
    {
        $this->loadLedger();

        $r = app(SpendingReport::class)->forMonth('2026-08');

        $this->assertSame(self::PAID, $this->counted('2026-08'));
        $this->assertSame(['count' => 1, 'total_minor' => self::PAID], $r->cardPaymentsUnlinked['ARS']);
        $this->assertSame([], $r->cardPaymentsAdjusted);
    }

    public function test_with_a_confirmed_statement_only_the_unexplained_rest_of_the_payment_counts(): void
    {
        $this->loadLedger();
        $s = $this->statement();
        app(StatementConfirmationService::class)->confirm($s);

        $r = app(SpendingReport::class)->forMonth('2026-08');

        // El pago traía 66.713,21 que ya contó la compra de abril; quedan kiosco + intereses = 1.500,00.
        $this->assertSame(150000, $this->counted('2026-08'));
        $this->assertSame([self::PAID, 6671321, 150000], [$r->cardPaymentsAdjusted[0]['paid_minor'], $r->cardPaymentsAdjusted[0]['explained_minor'], $r->cardPaymentsAdjusted[0]['counted_minor']]);
        $this->assertSame([], $r->cardPaymentsUnlinked);
    }

    public function test_the_purchase_still_counts_in_its_own_month(): void
    {
        $this->loadLedger();
        app(StatementConfirmationService::class)->confirm($this->statement());

        $this->assertSame(6671321, $this->counted('2026-04'));
    }

    public function test_the_two_months_together_count_the_real_spending_once(): void
    {
        $this->loadLedger();
        app(StatementConfirmationService::class)->confirm($this->statement());

        // Antes: 66.713,21 + 68.213,21. Ahora: 66.713,21 + 1.500,00 = lo que realmente se compró (ML + kiosco + intereses).
        $this->assertSame(6671321 + 150000, $this->counted('2026-04') + $this->counted('2026-08'));
    }

    public function test_a_payment_smaller_than_the_matched_purchases_never_counts_negative(): void
    {
        $this->ledger([['2026-04-30', 'Mercado Libre', 6671321, 'Visa crédito', 'Entretenimiento']]);
        $this->ledger([['2026-08-03', 'Visa ARS', 1000000, 'Banco provincia Pesos', 'Cards']]);
        app(StatementConfirmationService::class)->confirm($this->statement());

        $r = app(SpendingReport::class)->forMonth('2026-08');

        $this->assertSame(0, $this->counted('2026-08'));
        $this->assertSame(1000000, $r->cardPaymentsAdjusted[0]['explained_minor']);     // "explicado" no pasa de lo pagado
    }

    public function test_only_purchase_lines_explain_a_payment(): void
    {
        $this->loadLedger();
        $this->ledger([['2026-07-23', 'Intereses cargados a mano', 50000, 'Visa crédito', 'Otro']]);
        $s = $this->statement();
        app(StatementConfirmationService::class)->confirm($s);
        // Aunque una línea de intereses quedara enlazada a un gasto, no es un consumo: no debe restarse del pago.
        $interest = \App\Models\CardStatementLine::query()->where('card_statement_id', $s->id)->where('kind', '!=', 'purchase')->firstOrFail();
        $interest->update(['matched_transaction_id' => \App\Models\Transaction::query()->where('description', 'Intereses cargados a mano')->value('id')]);

        $this->assertSame(150000, $this->counted('2026-08'));
    }

    public function test_the_api_exposes_the_adjustment(): void
    {
        $this->loadLedger();
        app(StatementConfirmationService::class)->confirm($this->statement());

        $d = $this->getJson('/api/v1/reports/spending?month=2026-08')->assertOk()->json('data');

        $this->assertSame('1500.00', $d['card_payments_adjusted'][0]['counted']['amount']);
        $this->assertSame('66713.21', $d['card_payments_adjusted'][0]['already_counted_as_purchases']['amount']);
        $this->assertSame([], $d['card_payments_without_statement']);
    }
}
