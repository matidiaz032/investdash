<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountSnapshot;
use App\Models\GoalSnapshot;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Services\Budge\BudgeImportService;
use App\Services\Ledger\LedgerImporter;
use App\Services\Ledger\NotionBootstrapParser;
use App\Services\Ledger\SourceFormatException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Unit\BudgeCsvParserTest;

class BudgeImportTest extends TestCase
{
    use RefreshDatabase;

    private const DIR = __DIR__ . '/../../storage/app/private/bootstrap/';
    private const REAL_BUDGE = self::DIR . 'budge-01-08-2026-14-10-2026_1791990896000.csv';
    private const REAL_NOTION = self::DIR . 'notion_gastos_2026-10-19.txt';

    private function service(): BudgeImportService
    {
        return $this->app->make(BudgeImportService::class);
    }

    public function test_imports_transactions_excluding_transfers_and_records_snapshots(): void
    {
        $r = $this->service()->import(BudgeCsvParserTest::sample(), '2026-10-14');

        // 5 filas: 2 transferencias (excluidas) + 3 reales.
        $this->assertSame(3, $r->ledger->new);
        $this->assertSame(2, $r->transfersExcluded);
        $this->assertSame(3, Transaction::query()->count());
        $this->assertSame([2, 2], [$r->accountsRecorded, $r->goalsRecorded]);

        $batch = ImportBatch::query()->firstOrFail();
        $this->assertSame('budge_csv', $batch->source);
        $this->assertSame('2026-10-14', $batch->exported_on->toDateString());
        $this->assertSame(['2026-08-01', '2026-10-14'], [$batch->range_from->toDateString(), $batch->range_to->toDateString()]);
        $this->assertSame(2, $batch->rows_transfer);
    }

    public function test_range_comes_from_the_declared_period_not_from_the_rows(): void
    {
        // Las filas van del 03-08 al 26-09, pero el export declara 01-08..14-10: eso es lo que cuenta.
        $this->service()->import(BudgeCsvParserTest::sample(), '2026-10-14');

        $this->assertSame('2026-08-01', ImportBatch::query()->first()->range_from->toDateString());
    }

    public function test_accounts_get_currency_and_savings_flag_and_a_balance_snapshot(): void
    {
        $this->service()->import(BudgeCsvParserTest::sample(), '2026-10-14');

        $paypal = Account::query()->where('name', 'PayPal')->firstOrFail();
        $this->assertSame('USD', trim($paypal->currency));
        $this->assertTrue((bool) $paypal->is_savings);

        $visa = AccountSnapshot::query()->whereHas('account', fn ($q) => $q->where('name', 'Visa crédito'))->firstOrFail();
        $this->assertSame(-6671321, $visa->balance_minor);
        $this->assertSame(25600000, $visa->credit_limit_minor);
    }

    public function test_goals_are_stored_with_each_amount_in_its_own_currency(): void
    {
        $this->service()->import(BudgeCsvParserTest::sample(), '2026-10-14');

        $g = GoalSnapshot::query()->where('name', 'Notebook')->firstOrFail();
        $this->assertSame(['USD', 'ARS'], [trim($g->required_currency), trim($g->accumulated_currency)]);
        $this->assertSame('2026-06-19', $g->planned_on->toDateString());
        $this->assertSame('Mejor que la PC, "de escritorio"', $g->description);
    }

    public function test_reimporting_the_same_file_changes_nothing(): void
    {
        $raw = BudgeCsvParserTest::sample();
        $this->service()->import($raw, '2026-10-14');
        $second = $this->service()->import($raw, '2026-10-14');

        $this->assertTrue($second->ledger->batchAlreadyImported);
        $this->assertSame(0, $second->accountsRecorded);
        $this->assertSame(3, Transaction::query()->count());
        $this->assertSame(1, ImportBatch::query()->count());
        $this->assertSame(2, AccountSnapshot::query()->count()); // no se duplican las fotos
        $this->assertSame(2, GoalSnapshot::query()->count());
    }

    public function test_a_later_export_only_adds_the_new_rows_and_a_fresh_snapshot(): void
    {
        $this->service()->import(BudgeCsvParserTest::sample(), '2026-10-14');

        // Quincena siguiente: repite una fila ya importada y suma una nueva.
        $next = BudgeCsvParserTest::sample([
            'meta' => "Format version,Period,User ID\n1,15-10-2026..31-10-2026,x\n",
            'tx' => "\nDate,Payment,Is paid,Amount,Currency,Account,Category,Subcategory,Goal,Description\n" .
                "05-08-2026,Fruta/Verdura,true,-14538.50,ARS,Prex,Comida,Verduleria,,\n" .
                "16-10-2026,Pan,true,-1500,ARS,Prex,Comida,,,\n",
        ]);
        $r = $this->service()->import($next, '2026-10-31');

        $this->assertSame(1, $r->ledger->new);
        $this->assertSame(1, $r->ledger->duplicate);
        $this->assertSame(4, Transaction::query()->count());
        $this->assertSame(2, ImportBatch::query()->count());
        $this->assertSame(4, AccountSnapshot::query()->count()); // una foto de saldos por exportación
    }

    public function test_everything_rolls_back_if_the_snapshots_fail(): void
    {
        DB::listen(function ($q) {
            if (preg_match('/insert into [`"]goal_snapshots[`"]/i', $q->sql)) {
                throw new \RuntimeException('falla simulada en goals');
            }
        });

        try {
            $this->service()->import(BudgeCsvParserTest::sample(), '2026-10-14');
            $this->fail('Tenía que fallar.');
        } catch (\RuntimeException) {
            // esperado
        }

        // Las transacciones ya se habían escrito cuando falló el último paso: tampoco pueden quedar.
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());
        $this->assertSame(0, AccountSnapshot::query()->count());
        $this->assertSame(0, Account::query()->count());
    }

    public function test_an_invalid_file_imports_nothing(): void
    {
        $this->expectException(SourceFormatException::class);
        try {
            $this->service()->import(str_replace('03-08-2026,Kunn', '31-02-2026,Kunn', BudgeCsvParserTest::sample()), '2026-10-14');
        } finally {
            $this->assertSame(0, Transaction::query()->count());
            $this->assertSame(0, ImportBatch::query()->count());
        }
    }

    public function test_invalid_export_date_is_rejected(): void
    {
        $this->expectException(SourceFormatException::class);
        $this->service()->import(BudgeCsvParserTest::sample(), '14/10/2026');
    }

    public function test_command_derives_the_export_date_from_the_filename_timestamp(): void
    {
        // 1791990896000 ms = 2026-10-14 12:14 en Buenos Aires.
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'budge' . uniqid();
        mkdir($dir);
        $path = $dir . DIRECTORY_SEPARATOR . 'budge-01-08-2026-14-10-2026_1791990896000.csv';
        file_put_contents($path, BudgeCsvParserTest::sample());

        $this->artisan('ledger:import-budge', ['path' => $path, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ImportBatch::query()->count());

        $this->artisan('ledger:import-budge', ['path' => $path])->assertSuccessful();
        $this->assertSame('2026-10-14', ImportBatch::query()->firstOrFail()->exported_on->toDateString());

        unlink($path);
        rmdir($dir);
    }

    public function test_command_asks_for_the_date_when_the_filename_has_no_timestamp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'budge');
        file_put_contents($path, BudgeCsvParserTest::sample());

        $this->artisan('ledger:import-budge', ['path' => $path])->assertFailed();
        $this->artisan('ledger:import-budge', ['path' => $path, '--exported-on' => '2026-10-14'])->assertSuccessful();

        unlink($path);
    }

    public function test_command_rejects_a_broken_file_without_importing(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'budge');
        file_put_contents($path, "esto no es un CSV de Budge\n");

        $this->artisan('ledger:import-budge', ['path' => $path, '--exported-on' => '2026-10-14'])->assertFailed();
        $this->assertSame(0, ImportBatch::query()->count());

        unlink($path);
    }

    /**
     * Regresión con tus datos reales. Las 185 filas no-transferencia del CSV de Budge son exactamente
     * el lote 2 que ya está cargado desde Notion, así que importarlo NO debe agregar ninguna.
     */
    public function test_real_budge_export_matches_what_notion_already_loaded(): void
    {
        if (! is_file(self::REAL_BUDGE) || ! is_file(self::REAL_NOTION)) {
            $this->markTestSkipped('Faltan los archivos personales (no se versionan).');
        }

        foreach ((new NotionBootstrapParser())->parse(file_get_contents(self::REAL_NOTION)) as ['meta' => $m, 'rows' => $rows]) {
            $this->app->make(LedgerImporter::class)->import($m, $rows);
        }
        $this->assertSame(476, Transaction::query()->count());

        $r = $this->service()->import(file_get_contents(self::REAL_BUDGE), '2026-10-14');

        $this->assertSame(185, $r->ledger->duplicate, 'Las 185 transacciones reales ya estaban cargadas');
        $this->assertSame(0, $r->ledger->new);
        $this->assertSame(104, $r->transfersExcluded);
        $this->assertSame([], $r->warnings);
        $this->assertSame(476, Transaction::query()->count());
        $this->assertSame([33, 7], [$r->accountsRecorded, $r->goalsRecorded]);
        $this->assertSame(['2026-08-01', '2026-10-14'], [$r->periodFrom, $r->periodTo]);

        $balanz = AccountSnapshot::query()->whereHas('account', fn ($q) => $q->where('name', 'Balanz ARS'))->firstOrFail();
        $this->assertSame(33167000, $balanz->balance_minor); // coincide con el saldo del fondo (ARS 331.670)
    }
}
