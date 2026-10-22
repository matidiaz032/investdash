<?php

namespace Tests\Feature;

use App\Models\FundBalance;
use App\Models\FundContribution;
use App\Models\FundInstrument;
use App\Models\LegacySnapshot;
use App\Models\Setting;
use App\Services\Fund\Legacy\JsonFileLegacyStoreSource;
use App\Services\Fund\Legacy\LegacyFundImporter;
use App\Services\Fund\Legacy\LegacyImportException;
use App\Services\Fund\Legacy\LegacyImportReport;
use App\Services\Fund\Legacy\LegacyStoreSource;
use Database\Seeders\FundInstrumentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegacyFundImportTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = __DIR__ . '/../Fixtures/legacy_store_rev19.json';

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_file(self::FIXTURE)) {
            $this->markTestSkipped('Falta tests/Fixtures/legacy_store_rev19.json (datos personales, no se versionan).');
        }
        $this->seed(FundInstrumentSeeder::class);
    }

    private function importer(): LegacyFundImporter
    {
        return new LegacyFundImporter(targetMonths: 2);
    }

    private function fixtureRaw(): string
    {
        return file_get_contents(self::FIXTURE);
    }

    private function runImport(?string $raw = null): LegacyImportReport
    {
        return $this->importer()->import(JsonFileLegacyStoreSource::parse($raw ?? $this->fixtureRaw()));
    }

    private function balance(string $key): string
    {
        $instrument = FundInstrument::query()->where('key', $key)->firstOrFail();

        return FundBalance::query()->where('fund_instrument_id', $instrument->id)->firstOrFail()->money()->toDecimalString();
    }

    public function test_migrates_fund_balances_without_losing_anything(): void
    {
        $this->runImport();

        $this->assertSame('331670.00', $this->balance('money_market_pesos'));
        $this->assertSame('150.03', $this->balance('dolar_corto_plazo'));
        $this->assertSame('46.000000', $this->balance('usdt_bingx'));
        $this->assertSame('60.00', $this->balance('dolar_brubank'));
    }

    public function test_migrates_all_contributions_with_their_allocations(): void
    {
        $report = $this->runImport();

        $this->assertSame(5, FundContribution::query()->count());
        $this->assertSame(5, $report->contributions);
        $this->assertSame(86000000, (int) FundContribution::query()->sum('amount_minor'));

        // El aporte de Brubank del 2026-10-09 conserva sus 60 USD y no tiene nada en Dólar CP.
        $oct = FundContribution::query()->where('legacy_id', 1791554271596)->firstOrFail();
        $units = $oct->allocations()->with('instrument')->get()->mapWithKeys(
            fn ($a) => [$a->instrument->key => $a->instrument->money($a->units_minor)->toDecimalString()]
        );
        $this->assertSame('60.00', $units['dolar_brubank']);
        $this->assertSame('0.00', $units['dolar_corto_plazo']);
        $this->assertSame('58020.00', $units['money_market_pesos']);
    }

    public function test_import_is_idempotent_for_the_same_file(): void
    {
        $first = $this->runImport();
        $second = $this->runImport();

        $this->assertFalse($first->skipped);
        $this->assertTrue($second->skipped);
        $this->assertSame(5, FundContribution::query()->count());
        $this->assertSame(1, LegacySnapshot::query()->count());
        $this->assertSame(4, FundBalance::query()->count());
    }

    public function test_a_newer_file_updates_by_legacy_id_instead_of_duplicating(): void
    {
        $this->runImport();

        $data = json_decode($this->fixtureRaw(), true);
        $data['rev'] = 20;
        $data['state']['contributions'][] = [
            'id' => 1791999999999, 'date' => '2026-10-20', 'income' => 1500000, 'amount' => 150000, 'rate' => 1540,
            'alloc' => ['money_market_pesos' => ['ars' => 150000, 'units' => 150000]],
        ];
        $data['state']['balances']['money_market_pesos'] = 481670;

        $report = $this->runImport(json_encode($data));

        $this->assertFalse($report->skipped);
        $this->assertSame(6, FundContribution::query()->count());
        $this->assertSame(2, LegacySnapshot::query()->count());
        $this->assertSame('481670.00', $this->balance('money_market_pesos'));
    }

    public function test_reconciliation_is_reported_but_never_corrected(): void
    {
        $report = $this->runImport();

        // Money Market cierra (el aporte del 11-09 ya está en el ledger); Dólar CP y USDT quedan como estaban.
        $this->assertSame('0.00', $report->reconciliation['money_market_pesos']['delta']->toDecimalString());
        $this->assertSame('-92.97', $report->reconciliation['dolar_corto_plazo']['delta']->toDecimalString());
        $this->assertSame('-0.780000', $report->reconciliation['usdt_bingx']['delta']->toDecimalString());
        $this->assertSame('0.00', $report->reconciliation['dolar_brubank']['delta']->toDecimalString());
        // El saldo real sigue siendo el del JSON, no el que "cerraría" el ledger.
        $this->assertSame('150.03', $this->balance('dolar_corto_plazo'));
    }

    public function test_target_follows_the_two_month_policy(): void
    {
        $this->runImport();

        $this->assertSame(128600000, Setting::read('fund.monthly_expenses_minor'));
        $this->assertSame(2, Setting::read('fund.target_months'));
        $this->assertSame(257200000, Setting::read('fund.target_minor')); // ARS 2.572.000
    }

    public function test_instrument_yield_and_target_share_come_from_the_json(): void
    {
        $this->runImport();

        $brubank = FundInstrument::query()->where('key', 'dolar_brubank')->firstOrFail();
        $this->assertEquals('0.0663', $brubank->annual_yield);
        $this->assertEquals('0.0000', $brubank->target_share);
        $this->assertEquals('0.4000', FundInstrument::query()->where('key', 'money_market_pesos')->value('target_share'));
    }

    public function test_keeps_the_raw_json_as_snapshot(): void
    {
        $this->runImport();

        $snapshot = LegacySnapshot::query()->firstOrFail();
        $this->assertSame(19, $snapshot->rev);
        $this->assertSame($this->fixtureRaw(), $snapshot->payload);
        $this->assertSame(hash('sha256', $this->fixtureRaw()), $snapshot->sha256);
    }

    public function test_unknown_instrument_aborts_and_leaves_nothing_behind(): void
    {
        $data = json_decode($this->fixtureRaw(), true);
        $data['state']['contributions'][0]['alloc']['cedears'] = ['ars' => 1, 'units' => 1];

        try {
            $this->runImport(json_encode($data));
            $this->fail('Tenía que abortar por instrumento desconocido.');
        } catch (LegacyImportException $e) {
            $this->assertStringContainsString('cedears', $e->getMessage());
        }

        $this->assertSame(0, FundContribution::query()->count());
        $this->assertSame(0, FundBalance::query()->count());
        $this->assertSame(0, LegacySnapshot::query()->count());
    }

    public function test_malformed_json_is_rejected(): void
    {
        $this->expectException(LegacyImportException::class);
        JsonFileLegacyStoreSource::parse('{"rev": 1}');
    }

    public function test_dry_run_command_changes_nothing(): void
    {
        $this->app->bind(LegacyStoreSource::class, fn () => new JsonFileLegacyStoreSource(self::FIXTURE));
        $this->app->bind(LegacyFundImporter::class, fn () => $this->importer());

        $this->artisan('fund:import-legacy --dry-run')->assertSuccessful();

        $this->assertSame(0, FundContribution::query()->count());
        $this->assertSame(0, LegacySnapshot::query()->count());
    }

    public function test_command_imports_and_a_second_run_is_a_noop(): void
    {
        $this->app->bind(LegacyStoreSource::class, fn () => new JsonFileLegacyStoreSource(self::FIXTURE));
        $this->app->bind(LegacyFundImporter::class, fn () => $this->importer());

        $this->artisan('fund:import-legacy')->assertSuccessful();
        $this->artisan('fund:import-legacy')->expectsOutputToContain('ya estaba importado')->assertSuccessful();

        $this->assertSame(5, FundContribution::query()->count());
        $this->assertSame(1, LegacySnapshot::query()->count());
    }
}
