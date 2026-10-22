<?php

namespace Tests\Feature;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Models\IncomeCollection;
use App\Services\Income\IncomeCollectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class IncomeCollectionTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private function service(): IncomeCollectionService
    {
        return app(IncomeCollectionService::class);
    }

    private function kunn(string $date, int $minor): void
    {
        $this->ledger([[$date, 'Kunn', $minor, 'PayPal', 'Salario']], TransactionKind::Income, Currency::USD);
    }

    // --- sincronización desde el ledger

    public function test_a_collection_belongs_to_the_month_that_was_worked_not_the_month_it_was_paid(): void
    {
        $this->kunn('2026-10-02', 102138);   // cobro de octubre = septiembre trabajado

        $this->assertSame(1, $this->service()->syncFromTransactions());

        $c = IncomeCollection::query()->firstOrFail();
        $this->assertSame('2026-09', $c->work_month);
        $this->assertSame(102138, $c->received_net_minor);
        $this->assertSame('2026-10-02', $c->received_on->toDateString());
        $this->assertNotNull($c->transaction_id);
    }

    public function test_a_payment_in_january_belongs_to_december_of_the_previous_year(): void
    {
        $this->kunn('2027-01-04', 100000);

        $this->service()->syncFromTransactions();

        $this->assertSame('2026-12', IncomeCollection::query()->value('work_month'));
    }

    public function test_syncing_twice_changes_nothing(): void
    {
        $this->kunn('2026-10-02', 102138);
        $this->kunn('2026-09-01', 97408);

        $this->assertSame(2, $this->service()->syncFromTransactions());
        $this->assertSame(0, $this->service()->syncFromTransactions());
        $this->assertSame(2, IncomeCollection::query()->count());
    }

    public function test_sync_never_overwrites_what_the_user_loaded_by_hand(): void
    {
        $this->kunn('2026-10-02', 102138);
        $this->service()->syncFromTransactions();
        $this->service()->record('2026-09', ['invoiced_gross' => '1080.00', 'paypal_fee' => '58.62']);

        $this->service()->syncFromTransactions();

        $c = IncomeCollection::query()->firstOrFail();
        $this->assertSame([108000, 5862], [$c->invoiced_gross_minor, $c->paypal_fee_minor]);
    }

    public function test_two_incomes_in_the_same_payment_month_are_added_up(): void
    {
        $this->kunn('2026-10-02', 100000);
        $this->kunn('2026-10-20', 5000);   // por ejemplo un bonus

        $this->service()->syncFromTransactions();

        $this->assertSame(105000, IncomeCollection::query()->firstOrFail()->received_net_minor);
    }

    public function test_only_kunn_income_in_usd_counts(): void
    {
        $this->ledger([['2026-10-02', 'Regalo', 100000, 'Prex', 'Salario']], TransactionKind::Income, Currency::USD);  // otro concepto
        $this->ledger([['2026-10-02', 'Kunn', 100000, 'PayPal', 'Otro']], TransactionKind::Income, Currency::USD);      // otra categoría
        $this->ledger([['2026-10-02', 'Kunn', 100000, 'Prex', 'Salario']], TransactionKind::Income, Currency::ARS);     // otra moneda
        $this->ledger([['2026-10-02', 'Kunn', 100000, 'PayPal', 'Salario']]);                                          // es un gasto

        $this->assertSame(0, $this->service()->syncFromTransactions());
    }

    // --- carga manual

    public function test_loads_the_invoice_and_the_paypal_fee_by_hand(): void
    {
        $c = $this->service()->record('2026-09', ['invoiced_gross' => '1080', 'paypal_fee' => '58.62']);

        $this->assertSame([108000, 5862, 'USD'], [$c->invoiced_gross_minor, $c->paypal_fee_minor, trim($c->currency)]);
    }

    public function test_a_field_not_sent_is_left_alone_and_null_clears_it(): void
    {
        $this->service()->record('2026-09', ['invoiced_gross' => '1080', 'paypal_fee' => '58.62']);

        $this->service()->record('2026-09', ['paypal_fee' => null]);

        $c = IncomeCollection::query()->firstOrFail();
        $this->assertSame(108000, $c->invoiced_gross_minor);   // no se mandó: queda
        $this->assertNull($c->paypal_fee_minor);               // null: se borra
    }

    public function test_a_fee_larger_than_the_invoice_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->record('2026-09', ['invoiced_gross' => '100', 'paypal_fee' => '100.01']);
    }

    public function test_invalid_month_and_too_many_decimals_are_rejected(): void
    {
        foreach ([['2026-13', ['invoiced_gross' => '1']], ['2026-09', ['invoiced_gross' => '1.234']]] as [$month, $vals]) {
            try {
                $this->service()->record($month, $vals);
                $this->fail('Tenía que rechazar.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- conciliación y comisión

    public function test_implied_fee_is_invoice_minus_what_arrived(): void
    {
        $this->kunn('2026-10-02', 102138);
        $this->service()->syncFromTransactions();
        $c = $this->service()->record('2026-09', ['invoiced_gross' => '1080']);

        $this->assertSame(5862, $c->impliedFeeMinor());                 // 1080,00 - 1021,38 = 58,62
        $this->assertEqualsWithDelta(0.0543, $c->impliedFeeRate(), 0.0001);
        $this->assertSame('implied', $c->reconciliation());
    }

    public function test_reconciliation_states(): void
    {
        $this->kunn('2026-10-02', 102138);
        $this->service()->syncFromTransactions();

        $this->assertSame('incomplete', IncomeCollection::query()->first()->reconciliation());                      // falta la factura
        $this->assertSame('ok', $this->service()->record('2026-09', ['invoiced_gross' => '1080', 'paypal_fee' => '58.62'])->reconciliation());
        $this->assertSame('mismatch', $this->service()->record('2026-09', ['paypal_fee' => '60.00'])->reconciliation()); // la comisión cargada no cierra
    }

    public function test_observed_fee_rate_uses_only_collections_that_have_invoice_and_payment(): void
    {
        $this->kunn('2026-10-02', 102138);
        $this->kunn('2026-09-01', 97408);
        $this->service()->syncFromTransactions();
        $this->service()->record('2026-09', ['invoiced_gross' => '1080']);   // solo septiembre tiene factura

        $fee = $this->service()->observedFeeRate();

        $this->assertSame(1, $fee['sample']);
        $this->assertEqualsWithDelta(0.0543, $fee['rate'], 0.0001);
    }

    public function test_without_data_there_is_no_observed_rate(): void
    {
        $this->assertSame(['rate' => null, 'sample' => 0], $this->service()->observedFeeRate());
    }

    public function test_importing_a_budge_file_refreshes_the_collections(): void
    {
        $csv = \Tests\Unit\BudgeCsvParserTest::sample([
            'tx' => "\nDate,Payment,Is paid,Amount,Currency,Account,Category,Subcategory,Goal,Description\n" .
                "02-10-2026,Kunn,true,1021.38,USD,PayPal,Salario,,,\n",
        ]);
        $path = tempnam(sys_get_temp_dir(), 'budge');
        file_put_contents($path, $csv);

        $this->artisan('ledger:import-budge', ['path' => $path, '--exported-on' => '2026-10-14'])->assertSuccessful();

        $this->assertSame('2026-09', IncomeCollection::query()->value('work_month'));
        unlink($path);
    }
}
