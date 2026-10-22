<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\KindRule;
use App\Models\Transaction;
use App\Services\Classification\KindRuleService;
use App\Services\Reports\SpendingReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class LedgerManagementTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const API = '/api/v1';

    private function imported(): void
    {
        $this->ledger([
            ['2026-09-03', 'Luz', 5_000_000, 'Brubank', 'Services'],
            ['2026-09-05', 'Verdulería', 1_000_000, 'Prex', 'Comida'],
            ['2026-09-20', 'Pan', 150_000, 'Prex', 'Comida'],
            ['2026-10-02', 'Verdulería', 1_200_000, 'Prex', 'Comida'],
        ]);
    }

    private function account(string $name): int
    {
        return Account::query()->where('name', $name)->value('id');
    }

    private function category(string $name): int
    {
        return Category::query()->where('name', $name)->value('id');
    }

    private function manual(array $o = []): array
    {
        return $this->postJson(self::API . '/transactions', $o + [
            'account_id' => $this->account('Prex'), 'category_id' => $this->category('Comida'), 'occurred_on' => '2026-09-25',
            'kind' => 'expense', 'amount' => '2500.50', 'currency' => 'ARS', 'description' => 'Garrafa', 'note' => 'a mano',
        ])->assertCreated()->json('data');
    }

    // ---------------------------------------------------------------- alta manual

    public function test_a_manual_expense_is_created_in_its_own_batch_and_marked_manual(): void
    {
        $this->imported();

        $t = $this->manual();

        $this->assertSame(['2500.50', 'ARS', true, false], [$t['amount']['amount'], $t['amount']['currency'], $t['manual'], $t['edited']]);
        $this->assertSame('manual', Transaction::query()->findOrFail($t['id'])->batch->source);
        $this->assertSame(1, ImportBatch::query()->where('source', 'manual')->count());
        $this->manual(['description' => 'Otra']);
        $this->assertSame(1, ImportBatch::query()->where('source', 'manual')->count());      // un solo lote para todo lo manual
    }

    public function test_a_manual_expense_counts_in_the_spending_report_and_gets_its_classification(): void
    {
        $this->imported();
        app(KindRuleService::class)->set(Category::query()->where('name', 'Comida')->firstOrFail(), ExpenseKind::Essential);

        $t = $this->manual();

        $this->assertSame('essential', $t['classification']);
        $r = app(SpendingReport::class)->forMonth('2026-09');
        $this->assertSame(1_000_000 + 150_000 + 250_050, $r->expenseByKind['ARS']['essential']);
    }

    public function test_manual_creation_is_validated(): void
    {
        $this->imported();
        $base = ['account_id' => $this->account('Prex'), 'occurred_on' => '2026-09-25', 'kind' => 'expense', 'amount' => '10', 'currency' => 'ARS', 'description' => 'x'];

        $this->postJson(self::API . '/transactions', [])->assertStatus(422);
        $this->postJson(self::API . '/transactions', ['amount' => '10,5'] + $base)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson(self::API . '/transactions', ['amount' => '0'] + $base)->assertStatus(422)->assertJsonPath('message', 'El monto debe ser mayor a cero.');
        $this->postJson(self::API . '/transactions', ['kind' => 'gasto'] + $base)->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->postJson(self::API . '/transactions', ['currency' => 'EUR'] + $base)->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->postJson(self::API . '/transactions', ['account_id' => 999] + $base)->assertStatus(422)->assertJsonValidationErrors('account_id');
        $this->postJson(self::API . '/transactions', ['occurred_on' => '2026-02-31'] + $base)->assertStatus(422);
        $this->postJson(self::API . '/transactions', ['description' => '   '] + $base)->assertStatus(422);
        $this->assertSame(4, Transaction::query()->count());
    }

    public function test_a_dollar_expense_keeps_its_currency(): void
    {
        $this->imported();

        $t = $this->manual(['currency' => 'USD', 'amount' => '20', 'description' => 'Anthropic']);

        $this->assertSame(['20.00', 'USD'], [$t['amount']['amount'], $t['amount']['currency']]);
    }

    // ---------------------------------------------------------------- edición

    public function test_editing_a_manual_row_changes_it_and_refreshes_the_concept(): void
    {
        $this->imported();
        $t = $this->manual();

        $u = $this->putJson(self::API . "/transactions/{$t['id']}", ['description' => 'Garrafa 10kg', 'amount' => '3000', 'category_id' => $this->category('Services')])
            ->assertOk()->json('data');

        $this->assertSame(['Garrafa 10kg', '3000.00', 'Services'], [$u['description'], $u['amount']['amount'], $u['category']['name']]);
        $this->assertSame('garrafa 10kg', Transaction::query()->findOrFail($t['id'])->concept_key);
        $this->assertFalse($u['edited']);                       // lo manual no se marca "editado": nunca fue importado
    }

    public function test_an_imported_row_can_be_edited_and_is_flagged_but_keeps_its_fingerprint(): void
    {
        $this->imported();
        $row = Transaction::query()->where('description', 'Pan')->firstOrFail();
        $fingerprint = $row->fingerprint;

        $u = $this->putJson(self::API . "/transactions/{$row->id}", ['amount' => '1600', 'category_id' => $this->category('Services')])->assertOk()->json('data');

        $this->assertSame(['1600.00', true, false], [$u['amount']['amount'], $u['edited'], $u['manual']]);
        $this->assertSame($fingerprint, $row->fresh()->fingerprint);
    }

    public function test_reimporting_the_same_rows_after_an_edit_does_not_duplicate_them(): void
    {
        $this->imported();
        $row = Transaction::query()->where('description', 'Pan')->firstOrFail();
        $this->putJson(self::API . "/transactions/{$row->id}", ['amount' => '1600', 'description' => 'Pan de campo'])->assertOk();

        // Otro lote que solapa el mismo gasto original: el fingerprint conservado lo reconoce.
        $this->ledger([['2026-09-20', 'Pan', 150_000, 'Prex', 'Comida']]);

        $this->assertSame(4, Transaction::query()->count());
    }

    public function test_changing_only_the_currency_keeps_the_written_amount(): void
    {
        $this->imported();
        $t = $this->manual(['amount' => '40']);

        $u = $this->putJson(self::API . "/transactions/{$t['id']}", ['currency' => 'USD'])->assertOk()->json('data');

        $this->assertSame(['40.00', 'USD'], [$u['amount']['amount'], $u['amount']['currency']]);
    }

    public function test_a_category_can_be_cleared_on_a_row(): void
    {
        $this->imported();
        $t = $this->manual();

        $u = $this->putJson(self::API . "/transactions/{$t['id']}", ['category_id' => null])->assertOk()->json('data');

        $this->assertNull($u['category']);
        $this->assertSame('unclassified', $u['classification']);
    }

    public function test_editing_validates_and_a_missing_row_is_a_404(): void
    {
        $this->imported();
        $t = $this->manual();

        $this->putJson(self::API . "/transactions/{$t['id']}", ['amount' => '-5'])->assertStatus(422);
        $this->putJson(self::API . "/transactions/{$t['id']}", ['kind' => 'otro'])->assertStatus(422);
        $this->putJson(self::API . '/transactions/9999', ['amount' => '5'])->assertNotFound();
    }

    // ---------------------------------------------------------------- baja

    public function test_a_manual_row_can_be_deleted_but_an_imported_one_cannot(): void
    {
        $this->imported();
        $t = $this->manual();
        $imported = Transaction::query()->where('description', 'Pan')->firstOrFail();

        $this->deleteJson(self::API . "/transactions/{$t['id']}")->assertNoContent();
        $this->assertSame(4, Transaction::query()->count());

        $this->deleteJson(self::API . "/transactions/{$imported->id}")->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'reimportar'));
        $this->assertSame(4, Transaction::query()->count());
    }

    // ---------------------------------------------------------------- consulta

    public function test_listing_filters_by_month_category_account_text_and_origin(): void
    {
        $this->imported();
        $this->manual();

        $count = fn (string $qs) => $this->getJson(self::API . '/transactions?' . $qs)->assertOk()->json('meta.total');

        $this->assertSame(5, $count(''));
        $this->assertSame(4, $count('month=2026-09'));
        $this->assertSame(1, $count('month=2026-10'));
        $this->assertSame(4, $count('category_id=' . $this->category('Comida')));
        $this->assertSame(1, $count('account_id=' . $this->account('Brubank')));
        $this->assertSame(2, $count('q=verdul'));
        $this->assertSame(1, $count('origin=manual'));
        $this->assertSame(4, $count('origin=imported'));
        $this->assertSame(0, $count('origin=edited'));
        $this->assertSame(0, $count('currency=USD'));
        $this->assertSame(0, $count('category_id=0'));
    }

    public function test_listing_filters_by_classification_and_reports_totals(): void
    {
        $this->imported();
        app(KindRuleService::class)->set(Category::query()->where('name', 'Services')->firstOrFail(), ExpenseKind::Committed);

        $fixed = $this->getJson(self::API . '/transactions?classification=committed')->assertOk()->json();
        $this->assertSame(['Luz'], array_column($fixed['data'], 'description'));

        $un = $this->getJson(self::API . '/transactions?classification=unclassified&month=2026-09')->assertOk()->json();
        $this->assertSame(2, $un['meta']['total']);
        $this->assertSame('11500.00', $un['meta']['totals']['ARS']['expense']['amount']);
    }

    public function test_listing_is_paginated_newest_first(): void
    {
        $this->imported();

        $p1 = $this->getJson(self::API . '/transactions?per_page=2&page=1')->assertOk()->json();
        $p2 = $this->getJson(self::API . '/transactions?per_page=2&page=2')->assertOk()->json();

        $this->assertSame([2, 2, 4, 2], [count($p1['data']), count($p2['data']), $p1['meta']['total'], $p1['meta']['pages']]);
        $this->assertSame('2026-10-02', $p1['data'][0]['date']);
        $this->assertSame('2026-09-03', $p2['data'][1]['date']);
        $this->getJson(self::API . '/transactions?per_page=500')->assertStatus(422);
    }

    public function test_incomes_are_not_classified(): void
    {
        $this->imported();
        $t = $this->manual(['kind' => 'income', 'description' => 'Venta usada']);

        $this->assertNull($t['classification']);
    }

    // ---------------------------------------------------------------- categorías

    public function test_categories_can_be_created_renamed_and_deleted_when_empty(): void
    {
        $this->imported();

        $id = $this->postJson(self::API . '/categories', ['name' => 'Mascotas'])->assertCreated()->json('data.id');
        $this->postJson(self::API . '/categories', ['name' => 'Mascotas'])->assertStatus(422);
        $this->putJson(self::API . "/categories/{$id}", ['name' => 'Pets 2'])->assertOk()->assertJsonPath('data.name', 'Pets 2');
        $this->putJson(self::API . "/categories/{$id}", ['name' => 'Comida'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'fusionar'));
        $this->deleteJson(self::API . "/categories/{$id}")->assertNoContent();
        $this->deleteJson(self::API . '/categories/' . $this->category('Comida'))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'movimientos'));
    }

    public function test_merging_moves_the_transactions_and_keeps_rules_without_overwriting(): void
    {
        $this->imported();
        $this->ledger([['2026-09-10', 'Carne', 800_000, 'Prex', 'Alimentos']]);
        $rules = app(KindRuleService::class);
        $comida = Category::query()->where('name', 'Comida')->firstOrFail();
        $alimentos = Category::query()->where('name', 'Alimentos')->firstOrFail();
        $rules->set($comida, ExpenseKind::Essential, 'Pan');
        $rules->set($alimentos, ExpenseKind::Committed, 'Pan');                 // choca con la de destino: gana la de destino
        $rules->set($alimentos, ExpenseKind::Essential, 'Carne');            // no choca: se conserva

        $res = $this->postJson(self::API . "/categories/{$alimentos->id}/merge", ['into_id' => $comida->id])->assertOk();

        $this->assertSame(1, $res->json('data.moved'));
        $this->assertNull(Category::query()->find($alimentos->id));
        $this->assertSame($comida->id, Transaction::query()->where('description', 'Carne')->value('category_id'));
        $this->assertSame(ExpenseKind::Essential, KindRule::query()->where('category_id', $comida->id)->where('concept_key', 'pan')->firstOrFail()->kind);
        $this->assertSame(ExpenseKind::Essential, KindRule::query()->where('category_id', $comida->id)->where('concept_key', 'carne')->firstOrFail()->kind);
        $this->postJson(self::API . "/categories/{$comida->id}/merge", ['into_id' => $comida->id])->assertStatus(422);
    }

    // ---------------------------------------------------------------- cuentas

    public function test_accounts_can_be_created_and_renamed(): void
    {
        $this->imported();

        $id = $this->postJson(self::API . '/accounts', ['name' => 'Ualá', 'currency' => 'ARS', 'role' => 'available'])->assertCreated()->assertJsonPath('data.role', 'available')->json('data.id');
        $this->postJson(self::API . '/accounts', ['name' => 'Ualá'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->putJson(self::API . "/accounts/{$id}", ['name' => 'Uala'])->assertOk()->assertJsonPath('data.name', 'Uala');
        $this->putJson(self::API . "/accounts/{$id}", ['name' => 'Prex'])->assertStatus(422);
    }

    // ---------------------------------------------------------------- conceptos y desglose por categoría

    public function test_concepts_show_the_effective_kind_and_where_it_comes_from(): void
    {
        $this->imported();
        $rules = app(KindRuleService::class);
        $rules->set(Category::query()->where('name', 'Comida')->firstOrFail(), ExpenseKind::Essential);
        $rules->set(Category::query()->where('name', 'Services')->firstOrFail(), ExpenseKind::Committed, 'Luz');
        $rules->setSeasonal(Category::query()->where('name', 'Services')->firstOrFail(), 'Luz', true);

        $items = collect($this->getJson(self::API . '/classification/concepts')->assertOk()->json('data'))->keyBy(fn ($i) => $i['concept']['key']);

        $this->assertSame(['committed', 'concept', true], [$items['luz']['kind'], $items['luz']['rule'], $items['luz']['seasonal']]);
        $this->assertSame(['essential', 'category', false], [$items['pan']['kind'], $items['pan']['rule'], $items['pan']['seasonal']]);
        $this->assertSame(3, $this->getJson(self::API . '/classification/concepts?category_id=' . $this->category('Comida'))->json('data.0.occurrences') + 1);   // verdulería: 2 + 1
    }

    public function test_the_report_breaks_spending_down_by_category_without_the_excluded(): void
    {
        $this->imported();
        $rules = app(KindRuleService::class);
        $rules->set(Category::query()->where('name', 'Comida')->firstOrFail(), ExpenseKind::Essential);
        $rules->set(Category::query()->where('name', 'Services')->firstOrFail(), ExpenseKind::Excluded);

        $d = $this->getJson(self::API . '/reports/spending?month=2026-09')->assertOk()->json('data.by_category.ARS');

        $this->assertSame(['Comida'], array_column($d, 'category'));                    // Services está excluido
        $this->assertSame(['11500.00', 2, '11500.00'], [$d[0]['total']['amount'], $d[0]['count'], $d[0]['kinds']['essential']['amount']]);
    }

    public function test_everything_is_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API . '/transactions')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson(self::API . '/categories', ['name' => 'x'])->assertForbidden();
    }
}
