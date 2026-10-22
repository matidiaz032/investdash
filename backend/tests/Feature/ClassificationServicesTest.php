<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Domain\Classification\WalletRole;
use App\Domain\Ledger\TransactionKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\KindRule;
use App\Models\Transaction;
use App\Services\Classification\ConceptStatsQuery;
use App\Services\Classification\KindResolver;
use App\Services\Classification\KindRuleService;
use App\Services\Reports\SpendingReport;
use Database\Seeders\WalletRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class ClassificationServicesTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private function category(string $name): Category
    {
        return Category::query()->where('name', $name)->firstOrFail();
    }

    // --- reglas

    public function test_importing_fills_the_normalized_concept_key(): void
    {
        $this->ledger([['2026-10-01', 'Verdulería ', 100, 'Prex', 'Comida']]);

        $this->assertSame('verduleria', Transaction::query()->firstOrFail()->concept_key);
    }

    public function test_setting_the_same_rule_twice_leaves_a_single_rule(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 100, 'Brubank', 'Services']]);
        $svc = app(KindRuleService::class);

        $svc->set($this->category('Services'), ExpenseKind::Committed, 'Luz');
        $svc->set($this->category('Services'), ExpenseKind::Committed, ' luz ');   // mismo concepto normalizado

        $this->assertSame(1, KindRule::query()->count());
    }

    public function test_changing_a_rule_updates_it_instead_of_adding_another(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 100, 'Brubank', 'Services']]);
        $svc = app(KindRuleService::class);

        $svc->set($this->category('Services'), ExpenseKind::Committed);
        $svc->set($this->category('Services'), ExpenseKind::Essential);

        $this->assertSame([ExpenseKind::Essential], KindRule::query()->pluck('kind')->all());
    }

    public function test_clear_removes_only_that_rule(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 100, 'Brubank', 'Services']]);
        $svc = app(KindRuleService::class);
        $svc->set($this->category('Services'), ExpenseKind::Essential);
        $svc->set($this->category('Services'), ExpenseKind::Committed, 'Luz');

        $this->assertTrue($svc->clear($this->category('Services'), 'Luz'));
        $this->assertFalse($svc->clear($this->category('Services'), 'Luz'));   // ya no estaba
        $this->assertSame(1, KindRule::query()->count());                       // queda la de la categoría
    }

    public function test_an_empty_concept_is_rejected(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 100, 'Brubank', 'Services']]);

        $this->expectException(InvalidArgumentException::class);
        app(KindRuleService::class)->set($this->category('Services'), ExpenseKind::Committed, '   ');
    }

    public function test_resolver_reads_the_rules_stored_in_the_database(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 100, 'Brubank', 'Services']]);
        $c = $this->category('Services');
        app(KindRuleService::class)->set($c, ExpenseKind::Essential);
        app(KindRuleService::class)->set($c, ExpenseKind::Committed, 'Internet');

        $r = KindResolver::fromDatabase();
        $this->assertSame(ExpenseKind::Committed, $r->resolve($c->id, 'internet'));
        $this->assertSame(ExpenseKind::Essential, $r->resolve($c->id, 'luz'));
    }

    // --- estadísticas

    public function test_stats_count_months_and_measure_variation_per_concept_and_currency(): void
    {
        $this->ledger([
            ['2026-04-09', 'Luz', 118920, 'Brubank', 'Services'],
            ['2026-05-08', 'Luz', 28254, 'Brubank', 'Services'],
            ['2026-06-09', 'Luz', 31645, 'Brubank', 'Services'],
            ['2026-06-10', 'Internet', 3300, 'Brubank', 'Services'],
        ]);

        $stats = collect(app(ConceptStatsQuery::class)->all())->keyBy('conceptKey');

        $luz = $stats['luz'];
        $this->assertSame([3, 3, 3], [$luz->occurrences, $luz->monthsPresent, $luz->windowMonths]); // abril..junio
        $this->assertGreaterThan(0.5, $luz->variation());
        $this->assertSame(1, $stats['internet']->monthsPresent);
    }

    public function test_stats_ignore_income_and_do_not_mix_currencies(): void
    {
        $this->ledger([['2026-04-01', 'Kunn', 100, 'PayPal', 'Salario']], TransactionKind::Income);
        $this->ledger([['2026-04-02', 'MSF', 2000, 'PayPal', 'Entretenimiento']], currency: \App\Domain\Money\Currency::USD);
        $this->ledger([['2026-04-03', 'MSF', 2000, 'PayPal', 'Entretenimiento']]);

        $stats = app(ConceptStatsQuery::class)->all();

        $this->assertCount(2, $stats); // el ingreso no cuenta; MSF en USD y en ARS son grupos distintos
    }

    // --- roles de billetera

    public function test_wallet_role_seeder_applies_the_users_scheme(): void
    {
        $this->ledger([
            ['2026-10-01', 'a', 1, 'Brubank', 'X'], ['2026-10-01', 'b', 1, 'Prex', 'X'],
            ['2026-10-01', 'c', 1, 'Efectivo', 'X'],
        ]);

        $this->seed(WalletRoleSeeder::class);

        $this->assertSame(WalletRole::Fixed, Account::query()->where('name', 'Brubank')->first()->role);
        $this->assertSame(WalletRole::Available, Account::query()->where('name', 'Prex')->first()->role);
        $this->assertNull(Account::query()->where('name', 'Efectivo')->first()->role); // no declarada: queda sin rol
    }

    public function test_wallet_role_seeder_never_overwrites_a_role_the_user_chose(): void
    {
        $this->ledger([['2026-10-01', 'a', 1, 'Brubank', 'X']]);
        Account::query()->where('name', 'Brubank')->update(['role' => WalletRole::Other->value]);

        $this->seed(WalletRoleSeeder::class);
        $this->seed(WalletRoleSeeder::class);

        $this->assertSame(WalletRole::Other, Account::query()->where('name', 'Brubank')->first()->role);
    }

    // --- reporte mensual

    private function seedMonth(): void
    {
        $this->ledger([
            ['2026-09-09', 'Luz', 2990786, 'Brubank', 'Services'],            // fijo, desde la cuenta de fijos
            ['2026-09-10', 'Internet', 3480000, 'Mercado Pago', 'Services'],   // fijo, desde disponible
            ['2026-09-11', 'Nelson', 9160775, 'Brubank', 'Supermercado'],      // variable desde la cuenta de fijos (fuga)
            ['2026-09-12', 'Pan', 170000, 'Prex', 'Comida'],                   // variable
            ['2026-09-13', 'FCI', 12000000, 'Balanz ARS', 'Inversión'],        // excluido
            ['2026-09-14', 'Cosa rara', 500000, 'Prex', 'Otro'],               // sin clasificar
            ['2026-08-31', 'Pan', 999, 'Prex', 'Comida'],                      // otro mes: no entra
            ['2026-10-01', 'Pan', 999, 'Prex', 'Comida'],                      // otro mes: no entra
        ]);
        $this->ledger([['2026-09-01', 'Kunn', 97408, 'PayPal', 'Salario']], TransactionKind::Income, \App\Domain\Money\Currency::USD);

        $this->seed(WalletRoleSeeder::class);
        $svc = app(KindRuleService::class);
        $svc->set($this->category('Supermercado'), ExpenseKind::Essential);
        $svc->set($this->category('Comida'), ExpenseKind::Essential);
        $svc->set($this->category('Inversión'), ExpenseKind::Excluded);
        $svc->set($this->category('Services'), ExpenseKind::Committed);
    }

    public function test_monthly_report_splits_by_kind_and_keeps_unclassified_apart(): void
    {
        $this->seedMonth();

        $r = app(SpendingReport::class)->forMonth('2026-09');

        $ars = $r->expenseByKind['ARS'];
        $this->assertSame(2990786 + 3480000, $ars['committed']);
        $this->assertSame(9160775 + 170000, $ars['essential']);
        $this->assertSame(12000000, $ars['excluded']);
        $this->assertSame(500000, $ars['unclassified']);
    }

    public function test_budget_expense_excludes_investments_but_includes_what_is_unclassified(): void
    {
        $this->seedMonth();

        $r = app(SpendingReport::class)->forMonth('2026-09');

        $this->assertSame(2990786 + 3480000 + 9160775 + 170000 + 500000, $r->budgetExpense('ARS'));
    }

    public function test_report_measures_variable_spending_leaking_through_the_fixed_wallet(): void
    {
        $this->seedMonth();

        $byRole = app(SpendingReport::class)->forMonth('2026-09')->byWalletRole['ARS'];

        $this->assertSame(9160775, $byRole['fixed']['essential']);          // supermercado pagado desde Brubank
        $this->assertSame(2990786, $byRole['fixed']['committed']);
        $this->assertSame(3480000, $byRole['available']['committed']);          // internet pagado desde el disponible
        $this->assertSame(500000, $byRole['available']['unclassified']);
        $this->assertSame(12000000, $byRole['unassigned']['excluded']);     // Balanz no tiene rol
    }

    public function test_report_keeps_income_and_currencies_separate_and_ignores_other_months(): void
    {
        $this->seedMonth();

        $r = app(SpendingReport::class)->forMonth('2026-09');

        $this->assertSame(['USD' => 97408], $r->income);
        $this->assertArrayNotHasKey('USD', $r->expenseByKind);
        $this->assertSame(9160775 + 170000, $r->expenseByKind['ARS']['essential']); // los Pan de agosto/octubre no suman
    }

    public function test_report_lists_the_biggest_unclassified_items_first(): void
    {
        $this->seedMonth();
        $this->ledger([['2026-09-20', 'Otra rara', 900000, 'Prex', 'Otro']]);

        $top = app(SpendingReport::class)->forMonth('2026-09')->unclassified;

        $this->assertSame('Otra rara', $top[0]['concept']);
        $this->assertSame(['Cosa rara'], [$top[1]['concept']]);
    }

    public function test_an_empty_month_is_a_valid_report(): void
    {
        $r = app(SpendingReport::class)->forMonth('2030-01');

        $this->assertSame([], $r->expenseByKind);
        $this->assertSame(0, $r->budgetExpense('ARS'));
    }

    public function test_invalid_month_format_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(SpendingReport::class)->forMonth('2026-13');
    }
}
