<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\KindRule;
use App\Services\Budge\BudgeImportService;
use App\Services\Classification\KindRuleService;
use Database\Seeders\WalletRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;
use Tests\Unit\BudgeCsvParserTest;

class ClassificationApiTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const API = '/api/v1';

    private function category(string $name): Category
    {
        return Category::query()->where('name', $name)->firstOrFail();
    }

    private function seedLedger(): void
    {
        // Seis meses para que haya historia suficiente para sugerir por estadística.
        foreach (['2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09'] as $i => $m) {
            $this->ledger([
                ["{$m}-10", 'Garrafa', 2300000 + ($i * 10000), 'Efectivo', 'Casa'],
                ["{$m}-11", 'Luz', 2800000 + ($i * 2500000), 'Brubank', 'Services'],
                ["{$m}-12", 'Nelson', 4000000, 'Prex', 'Supermercado'],
            ]);
        }
    }

    // --- cuentas

    public function test_lists_accounts_with_role_and_latest_balance(): void
    {
        app(BudgeImportService::class)->import(BudgeCsvParserTest::sample(), '2026-10-14');
        $this->seed(WalletRoleSeeder::class);

        $res = $this->getJson(self::API . '/accounts')->assertOk();

        $paypal = collect($res->json('data'))->firstWhere('name', 'PayPal');
        $this->assertSame('USD', $paypal['currency']);
        $this->assertSame(['amount' => '24.99', 'currency' => 'USD', 'as_of' => '2026-10-14'], $paypal['latest_balance']);
    }

    public function test_updates_an_account_role_and_can_clear_it(): void
    {
        $this->ledger([['2026-10-01', 'a', 1, 'Brubank', 'X']]);
        $id = Account::query()->where('name', 'Brubank')->value('id');

        $this->patchJson(self::API . "/accounts/{$id}", ['role' => 'fixed'])->assertOk()->assertJsonPath('data.role', 'fixed');
        $this->patchJson(self::API . "/accounts/{$id}", ['role' => null])->assertOk()->assertJsonPath('data.role', null);
    }

    public function test_rejects_an_invalid_or_missing_role(): void
    {
        $this->ledger([['2026-10-01', 'a', 1, 'Brubank', 'X']]);
        $id = Account::query()->where('name', 'Brubank')->value('id');

        $this->patchJson(self::API . "/accounts/{$id}", ['role' => 'banana'])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->patchJson(self::API . "/accounts/{$id}", [])->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_unknown_account_is_a_json_404(): void
    {
        $this->patchJson(self::API . '/accounts/999', ['role' => 'fixed'])->assertNotFound()->assertJsonStructure(['message']);
    }

    // --- reglas

    public function test_creating_a_rule_returns_201_and_repeating_it_returns_200_without_duplicating(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 1, 'Brubank', 'Services']]);
        $payload = ['category_id' => $this->category('Services')->id, 'kind' => 'committed', 'concept' => 'Luz'];

        $this->putJson(self::API . '/kind-rules', $payload)->assertCreated()->assertJsonPath('data.concept_key', 'luz');
        $this->putJson(self::API . '/kind-rules', $payload)->assertOk();

        $this->assertSame(1, KindRule::query()->count());
    }

    public function test_a_rule_without_concept_applies_to_the_whole_category(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 1, 'Brubank', 'Services']]);

        $this->putJson(self::API . '/kind-rules', ['category_id' => $this->category('Services')->id, 'kind' => 'essential'])
            ->assertCreated()->assertJsonPath('data.concept_key', '');

        $cats = $this->getJson(self::API . '/categories')->assertOk()->json('data');
        $this->assertSame('essential', collect($cats)->firstWhere('name', 'Services')['default_kind']);
    }

    public function test_rule_validation(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 1, 'Brubank', 'Services']]);

        $this->putJson(self::API . '/kind-rules', ['category_id' => 999, 'kind' => 'committed'])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->putJson(self::API . '/kind-rules', ['category_id' => $this->category('Services')->id, 'kind' => 'meh'])->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->putJson(self::API . '/kind-rules', [])->assertStatus(422)->assertJsonValidationErrors(['category_id', 'kind']);
    }

    public function test_deleting_a_rule(): void
    {
        $this->ledger([['2026-10-01', 'Luz', 1, 'Brubank', 'Services']]);
        $rule = app(KindRuleService::class)->set($this->category('Services'), ExpenseKind::Committed);

        $this->deleteJson(self::API . "/kind-rules/{$rule->id}")->assertNoContent();
        $this->deleteJson(self::API . "/kind-rules/{$rule->id}")->assertNotFound();
        $this->assertSame(0, KindRule::query()->count());
    }

    // --- sugerencias

    public function test_suggestions_come_with_reason_and_evidence_and_are_not_applied(): void
    {
        $this->seedLedger();

        $items = collect($this->getJson(self::API . '/classification/suggestions?scope=concept')->assertOk()->json('data'));

        $nelson = $items->first(fn ($i) => $i['concept']['key'] === 'nelson');
        $this->assertSame('essential', $nelson['suggestion']['kind']);              // por el nombre de la categoría

        $garrafa = $items->first(fn ($i) => $i['concept']['key'] === 'garrafa');
        $this->assertSame('occasional', $garrafa['suggestion']['kind']);                // por el nombre de la categoría (Casa)
        $this->assertSame(6, $garrafa['evidence']['months_present']);
        $this->assertSame('ARS', $garrafa['evidence']['average_monthly']['currency']);

        $this->assertSame(0, KindRule::query()->count());                           // sugerir no escribe nada
    }

    public function test_already_classified_items_disappear_from_the_suggestions(): void
    {
        $this->seedLedger();
        app(KindRuleService::class)->set($this->category('Casa'), ExpenseKind::Essential);
        app(KindRuleService::class)->set($this->category('Services'), ExpenseKind::Committed, 'Luz');

        $keys = collect($this->getJson(self::API . '/classification/suggestions?scope=concept')->json('data'))->pluck('concept.key');

        $this->assertNotContains('garrafa', $keys);   // cubierto por la regla de su categoría
        $this->assertNotContains('luz', $keys);       // cubierto por su regla de concepto
        $this->assertContains('nelson', $keys);
    }

    public function test_category_scope_lists_categories_without_a_default_rule(): void
    {
        $this->seedLedger();
        app(KindRuleService::class)->set($this->category('Casa'), ExpenseKind::Essential);

        $names = collect($this->getJson(self::API . '/classification/suggestions?scope=category')->json('data'))->pluck('category.name');

        $this->assertNotContains('Casa', $names);
        $this->assertContains('Supermercado', $names);
    }

    public function test_income_only_categories_are_not_offered_for_classification(): void
    {
        $this->seedLedger();
        $this->ledger([['2026-09-01', 'Kunn', 100, 'PayPal', 'Salario']], \App\Domain\Ledger\TransactionKind::Income);

        $names = collect($this->getJson(self::API . '/classification/suggestions?scope=category')->json('data'))->pluck('category.name');

        $this->assertNotContains('Salario', $names);
    }

    public function test_invalid_scope_is_rejected(): void
    {
        $this->getJson(self::API . '/classification/suggestions?scope=raro')->assertStatus(422);
    }

    // --- reporte

    public function test_spending_report_endpoint_formats_money_as_decimal_strings_per_currency(): void
    {
        $this->seedLedger();
        $this->seed(WalletRoleSeeder::class);
        app(KindRuleService::class)->set($this->category('Supermercado'), ExpenseKind::Essential);

        $d = $this->getJson(self::API . '/reports/spending?month=2026-09')->assertOk()->json('data');

        $this->assertSame('2026-09', $d['month']);
        $this->assertSame(['amount' => '40000.00', 'currency' => 'ARS'], $d['expenses_by_kind']['ARS']['essential']);
        $this->assertArrayHasKey('unclassified', $d['expenses_by_kind']['ARS']);
        $this->assertSame('ARS', $d['budget_expense']['ARS']['currency']);
        $this->assertNotEmpty($d['unclassified_top']);
    }

    public function test_spending_report_requires_a_valid_month(): void
    {
        $this->getJson(self::API . '/reports/spending')->assertStatus(422)->assertJsonValidationErrors('month');
        $this->getJson(self::API . '/reports/spending?month=2026-13')->assertStatus(422);
        $this->getJson(self::API . '/reports/spending?month=septiembre')->assertStatus(422);
    }

    // --- seguridad

    public function test_api_refuses_requests_that_do_not_come_from_localhost(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->getJson(self::API . '/accounts')
            ->assertForbidden()
            ->assertJsonPath('message', 'Esta API solo responde a pedidos desde localhost.');
    }

    public function test_remote_access_can_be_enabled_explicitly(): void
    {
        config(['investdash.api_allow_remote' => true]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API . '/accounts')->assertOk();
    }

    public function test_the_ipv6_loopback_is_also_local(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '::1'])->getJson(self::API . '/accounts')->assertOk();
    }
}
