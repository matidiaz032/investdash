<?php

namespace Tests\Feature;

use App\Domain\Ledger\NormalizedTransaction;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Services\Ledger\ImportBatchMeta;
use App\Services\Ledger\LedgerImporter;
use App\Services\Ledger\NotionBootstrapParser;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LedgerImporterTest extends TestCase
{
    use RefreshDatabase;

    private const REAL_FILE = __DIR__ . '/../../storage/app/private/bootstrap/notion_gastos_2026-10-19.txt';

    private function importer(): LedgerImporter
    {
        return new LedgerImporter();
    }

    private function meta(string $exportedOn = '2026-10-14', string $sha = 'aaa'): ImportBatchMeta
    {
        return new ImportBatchMeta('budge_csv', "lote {$exportedOn}", $exportedOn, str_pad($sha, 64, '0'));
    }

    private function tx(
        string $desc = 'Pan',
        int $minor = 150000,
        string $date = '2026-10-02',
        string $account = 'Prex',
        ?string $category = 'Comida',
        TransactionKind $kind = TransactionKind::Expense,
        Currency $cur = Currency::ARS,
    ): NormalizedTransaction {
        return new NormalizedTransaction($date, $kind, new Money($minor, $cur), $account, $category, $desc);
    }

    public function test_imports_rows_and_creates_accounts_and_categories(): void
    {
        $r = $this->importer()->import($this->meta(), [
            $this->tx('Pan', 150000, '2026-10-02', 'Prex', 'Comida'),
            $this->tx('Luz', 2825403, '2026-10-07', 'Brubank', 'Services'),
            $this->tx('Kunn', 102138, '2026-10-02', 'PayPal', 'Salario', TransactionKind::Income, Currency::USD),
        ]);

        $this->assertSame(3, $r->new);
        $this->assertSame(0, $r->duplicate);
        $this->assertSame(3, Transaction::query()->count());
        $this->assertSame(3, Account::query()->count());
        $this->assertSame(3, Category::query()->count());

        $kunn = Transaction::query()->where('description', 'Kunn')->firstOrFail();
        $this->assertSame('1021.38', $kunn->amount()->toDecimalString());
        $this->assertSame(Currency::USD, $kunn->amount()->currency);
        $this->assertSame(TransactionKind::Income, $kunn->kind);
    }

    public function test_batch_records_range_counts_and_export_date(): void
    {
        $this->importer()->import($this->meta('2026-10-14'), [
            $this->tx('a', 100, '2026-10-02'),
            $this->tx('b', 200, '2026-10-13'),
        ]);

        $batch = ImportBatch::query()->firstOrFail();
        $this->assertSame('2026-10-14', $batch->exported_on->toDateString());
        $this->assertSame('2026-10-02', $batch->range_from->toDateString());
        $this->assertSame('2026-10-13', $batch->range_to->toDateString());
        $this->assertSame([2, 2, 0], [$batch->rows_total, $batch->rows_new, $batch->rows_duplicate]);
    }

    public function test_importing_the_same_batch_twice_changes_nothing(): void
    {
        $rows = [$this->tx('Pan'), $this->tx('Luz', 999)];
        $first = $this->importer()->import($this->meta(), $rows);
        $second = $this->importer()->import($this->meta(), $rows);

        $this->assertFalse($first->batchAlreadyImported);
        $this->assertTrue($second->batchAlreadyImported);
        $this->assertSame(0, $second->new);
        $this->assertSame(2, Transaction::query()->count());
        $this->assertSame(1, ImportBatch::query()->count());
    }

    public function test_an_overlapping_range_only_adds_the_new_rows(): void
    {
        $this->importer()->import($this->meta('2026-10-14', 'one'), [$this->tx('a', 100), $this->tx('b', 200)]);

        // Exportación nueva (otra fecha y otro contenido) que repite 'a' y 'b' y suma 'c'.
        $r = $this->importer()->import($this->meta('2026-10-31', 'two'), [$this->tx('a', 100), $this->tx('b', 200), $this->tx('c', 300)]);

        $this->assertSame(1, $r->new);
        $this->assertSame(2, $r->duplicate);
        $this->assertSame(3, Transaction::query()->count());
        $this->assertSame(2, ImportBatch::query()->count());
    }

    public function test_legitimate_twins_in_the_same_file_are_both_kept(): void
    {
        // Dos panes de $1.500 el mismo día en la misma cuenta: son dos compras reales.
        $r = $this->importer()->import($this->meta(), [$this->tx('Pan', 150000), $this->tx('Pan', 150000)]);

        $this->assertSame(2, $r->new);
        $this->assertSame(2, Transaction::query()->count());
    }

    public function test_twins_do_not_duplicate_when_a_later_export_overlaps(): void
    {
        $this->importer()->import($this->meta('2026-10-14', 'one'), [$this->tx('Pan', 150000)]);

        // La exportación siguiente ya trae las dos: la primera es repetida, la segunda es nueva.
        $r = $this->importer()->import($this->meta('2026-10-31', 'two'), [$this->tx('Pan', 150000), $this->tx('Pan', 150000)]);

        $this->assertSame(1, $r->new);
        $this->assertSame(1, $r->duplicate);
        $this->assertSame(2, Transaction::query()->count());
    }

    public function test_recategorizing_later_does_not_create_a_duplicate(): void
    {
        $this->importer()->import($this->meta('2026-10-14', 'one'), [$this->tx('Pan', 150000, category: 'Comida')]);

        $r = $this->importer()->import($this->meta('2026-10-31', 'two'), [$this->tx('Pan', 150000, category: 'Extra food')]);

        $this->assertSame(0, $r->new);
        $this->assertSame(1, Transaction::query()->count());
    }

    public function test_database_rejects_a_duplicate_fingerprint_even_if_the_service_is_bypassed(): void
    {
        $this->importer()->import($this->meta(), [$this->tx('Pan')]);
        $existing = Transaction::query()->firstOrFail();

        $this->expectException(QueryException::class);
        Transaction::query()->create($existing->only([
            'import_batch_id', 'account_id', 'occurred_on', 'kind', 'amount_minor', 'currency', 'description', 'fingerprint',
        ]));
    }

    public function test_a_failure_halfway_leaves_nothing_behind(): void
    {
        // Se hace explotar justo DESPUÉS de que se ejecuta el INSERT de transacciones: para entonces ya
        // se escribieron el lote, las cuentas, las categorías y las filas. Todo eso tiene que revertirse.
        DB::listen(function ($query) {
            if (preg_match('/insert into [`"]transactions[`"]/i', $query->sql)) {
                throw new \RuntimeException('falla simulada tras escribir');
            }
        });

        try {
            $this->importer()->import($this->meta(), [$this->tx('Ok'), $this->tx('Luz', 999, account: 'Brubank', category: 'Services')]);
            $this->fail('Tenía que fallar.');
        } catch (\RuntimeException $e) {
            $this->assertSame('falla simulada tras escribir', $e->getMessage());
        }

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Category::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());
        $this->assertSame(0, Account::query()->count());
    }

    public function test_an_empty_batch_is_recorded_without_rows(): void
    {
        $r = $this->importer()->import($this->meta(), []);

        $this->assertSame(0, $r->total);
        $this->assertSame(1, ImportBatch::query()->count());
        $this->assertNull(ImportBatch::query()->first()->range_from);
    }

    public function test_notion_bootstrap_command_is_idempotent_and_dry_run_is_clean(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bootstrap');
        file_put_contents($path, "#batch|1|2026-10-14 histórico\n#batch|2|2026-10-14 Budge 01-08 al 14-10\n" .
            "2026-04-01¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1\n2026-08-03¦I¦USD¦1049.76¦PayPal¦Salario¦Kunn¦¦0¦2\n");

        $this->artisan('ledger:import-notion-bootstrap', ['path' => $path, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());

        $this->artisan('ledger:import-notion-bootstrap', ['path' => $path])->assertSuccessful();
        $this->artisan('ledger:import-notion-bootstrap', ['path' => $path])->assertSuccessful();

        $this->assertSame(2, Transaction::query()->count());
        $this->assertSame(2, ImportBatch::query()->count());
        unlink($path);
    }

    public function test_command_rejects_a_malformed_file_without_importing_anything(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bootstrap');
        file_put_contents($path, "#batch|1|2026-10-14 x\n2026-04-01¦G¦ARS¦4200¦Efectivo¦Comida¦Pan¦¦0¦1\n2026-04-02¦G¦ARS¦roto\n");

        $this->artisan('ledger:import-notion-bootstrap', ['path' => $path])->assertFailed();

        $this->assertSame(0, Transaction::query()->count());
        unlink($path);
    }

    /** Regresión contra los datos reales. Se saltea si el archivo personal no está (no se versiona). */
    public function test_real_bootstrap_file_matches_the_notion_checksums(): void
    {
        if (! is_file(self::REAL_FILE)) {
            $this->markTestSkipped('No está el archivo de bootstrap personal.');
        }

        foreach ((new NotionBootstrapParser())->parse(file_get_contents(self::REAL_FILE)) as ['meta' => $meta, 'rows' => $rows]) {
            $this->importer()->import($meta, $rows);
        }

        $this->assertSame(476, Transaction::query()->count());
        $this->assertSame(2, ImportBatch::query()->count());

        // Cantidad y suma (en unidad menor, mezclando monedas igual que el checksum de Notion) por mes.
        $expected = [
            '2026-04' => [71, 138255357], '2026-05' => [81, 171680742], '2026-06' => [65, 111509461],
            '2026-07' => [74, 145024780], '2026-08' => [69, 112508231], '2026-09' => [67, 135904021],
            '2026-10' => [49, 86155023],
        ];
        $actual = Transaction::query()->get()->groupBy(fn ($t) => $t->occurred_on->format('Y-m'))
            ->map(fn ($g) => [$g->count(), (int) $g->sum('amount_minor')])->sortKeys()->all();
        $this->assertSame($expected, $actual);

        $this->assertSame(26, Transaction::query()->where('currency', 'USD')->count());
        $this->assertSame(12, Transaction::query()->where('kind', 'income')->count());
        $this->assertSame(1, Transaction::query()->where('is_pending', true)->count());
    }
}
