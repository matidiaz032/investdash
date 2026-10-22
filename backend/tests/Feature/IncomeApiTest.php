<?php

namespace Tests\Feature;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Services\Income\IncomeCollectionService;
use Database\Seeders\HolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class IncomeApiTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const API = '/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HolidaySeeder::class);
    }

    // --- feriados

    public function test_holidays_endpoint_returns_each_layer_with_its_source_and_the_coverage(): void
    {
        $d = $this->getJson(self::API . '/holidays?year=2026')->assertOk()->json('data');

        $this->assertSame('official', $d['coverage']);
        $this->assertCount(2, $d['calendars']);
        $region = collect($d['calendars'])->firstWhere('scope', 'region');
        $this->assertCount(12, $region['days']);
        $this->assertStringStartsWith('https://', $region['source']['url']);
        $this->assertSame('2025-09-25', $region['source']['published_on']);
    }

    public function test_holidays_for_2027_report_provisional_coverage_and_for_unknown_years_missing(): void
    {
        $this->getJson(self::API . '/holidays?year=2027')->assertOk()->assertJsonPath('data.coverage', 'provisional');
        $this->getJson(self::API . '/holidays?year=2031')->assertOk()->assertJsonPath('data.coverage', 'missing')->assertJsonPath('data.calendars', []);
    }

    public function test_holidays_requires_a_valid_year(): void
    {
        $this->getJson(self::API . '/holidays')->assertStatus(422)->assertJsonValidationErrors('year');
        $this->getJson(self::API . '/holidays?year=abc')->assertStatus(422);
    }

    // --- proyección

    public function test_projection_returns_the_conservative_month_with_money_as_decimal_strings(): void
    {
        $d = $this->getJson(self::API . '/income/projection?from=2026-10&months=12')->assertOk()->json('data');

        $this->assertSame('2026-11', $d['conservative']['work_month']);
        $this->assertSame(19, $d['conservative']['working_days']);
        $this->assertSame(['amount' => '960.00', 'currency' => 'USD'], $d['conservative']['gross']);
        $this->assertSame('2026-12', $d['conservative']['paid_month']);
        $this->assertCount(12, $d['months']);
        $this->assertTrue($d['has_provisional']);
        $this->assertSame([], $d['skipped_months']);
        $this->assertSame('40.00', $d['params']['rate_per_day']['amount']);
    }

    public function test_projection_converts_to_pesos_only_with_the_manual_rate(): void
    {
        $without = $this->getJson(self::API . '/income/projection?from=2026-11&months=1')->json('data.conservative');
        $with = $this->getJson(self::API . '/income/projection?from=2026-11&months=1&usd_ars=1500.5')->json('data.conservative');

        $this->assertArrayNotHasKey('gross_ars', $without);
        $this->assertSame(['amount' => '1440480.00', 'currency' => 'ARS'], $with['gross_ars']);   // 960 × 1.500,5
    }

    public function test_projection_skips_months_without_a_calendar_instead_of_guessing(): void
    {
        $d = $this->getJson(self::API . '/income/projection?from=2027-12&months=3')->assertOk()->json('data');

        $this->assertSame(['2028-01', '2028-02'], $d['skipped_months']);
        $this->assertCount(1, $d['months']);
    }

    public function test_projection_adds_the_estimated_net_once_there_is_an_observed_fee(): void
    {
        $this->ledger([['2026-10-02', 'Kunn', 102138, 'PayPal', 'Salario']], TransactionKind::Income, Currency::USD);
        $svc = app(IncomeCollectionService::class);
        $svc->syncFromTransactions();
        $svc->record('2026-09', ['invoiced_gross' => '1080']);

        $d = $this->getJson(self::API . '/income/projection?from=2026-11&months=1')->json('data');

        $this->assertSame(1, $d['paypal_fee']['sample']);
        $this->assertSame(0.0543, $d['paypal_fee']['observed_rate']);
        $this->assertNotNull($d['paypal_fee']['note']);                                   // muestra chica: se avisa
        $this->assertSame('907.89', $d['conservative']['estimated_net']['amount']);       // 960 × (1 − 0,0543)
    }

    public function test_projection_without_observed_fee_has_no_net_estimate(): void
    {
        $d = $this->getJson(self::API . '/income/projection?from=2026-11&months=1')->json('data');

        $this->assertNull($d['paypal_fee']['observed_rate']);
        $this->assertArrayNotHasKey('estimated_net', $d['conservative']);
    }

    public function test_projection_validation(): void
    {
        $this->getJson(self::API . '/income/projection?from=2026-13')->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson(self::API . '/income/projection?months=25')->assertStatus(422)->assertJsonValidationErrors('months');
        $this->getJson(self::API . '/income/projection?usd_ars=1500,5')->assertStatus(422)->assertJsonValidationErrors('usd_ars');
        $this->getJson(self::API . '/income/projection?usd_ars=1500.12345')->assertStatus(422);
    }

    // --- cobros

    public function test_collections_compare_what_the_formula_expects_with_the_invoice_and_the_payment(): void
    {
        $this->ledger([['2026-10-02', 'Kunn', 102138, 'PayPal', 'Salario']], TransactionKind::Income, Currency::USD);
        app(IncomeCollectionService::class)->syncFromTransactions();

        $this->putJson(self::API . '/income/collections/2026-09', ['invoiced_gross' => 1080])->assertOk();
        $row = $this->getJson(self::API . '/income/collections')->assertOk()->json('data.0');

        $this->assertSame('2026-09', $row['work_month']);
        $this->assertSame(['amount' => '1080.00', 'currency' => 'USD'], $row['expected_gross']);   // la fórmula coincide con la factura
        $this->assertSame(22, $row['working_days']);
        $this->assertSame('1080.00', $row['invoiced_gross']['amount']);
        $this->assertSame('1021.38', $row['received_net']['amount']);
        $this->assertSame('58.62', $row['implied_fee']['amount']);
        $this->assertSame(0.0543, $row['implied_fee_rate']);
        $this->assertSame('implied', $row['reconciliation']);
    }

    public function test_putting_a_collection_creates_it_and_is_idempotent(): void
    {
        $payload = ['invoiced_gross' => '1080.00', 'paypal_fee' => '58.62'];

        $this->putJson(self::API . '/income/collections/2026-09', $payload)->assertOk()->assertJsonPath('data.paypal_fee.amount', '58.62');
        $this->putJson(self::API . '/income/collections/2026-09', $payload)->assertOk();

        $this->assertCount(1, $this->getJson(self::API . '/income/collections')->json('data'));
    }

    public function test_putting_null_clears_a_field(): void
    {
        $this->putJson(self::API . '/income/collections/2026-09', ['invoiced_gross' => '1080', 'paypal_fee' => '58.62'])->assertOk();

        $this->putJson(self::API . '/income/collections/2026-09', ['paypal_fee' => null])->assertOk()->assertJsonPath('data.paypal_fee', null)->assertJsonPath('data.invoiced_gross.amount', '1080.00');
    }

    public function test_collection_validation(): void
    {
        $this->putJson(self::API . '/income/collections/2026-09', ['invoiced_gross' => '1.234'])->assertStatus(422)->assertJsonValidationErrors('invoiced_gross');
        $this->putJson(self::API . '/income/collections/2026-09', ['invoiced_gross' => '-5'])->assertStatus(422);
        $this->putJson(self::API . '/income/collections/2026-09', ['invoiced_gross' => '100', 'paypal_fee' => '200'])->assertStatus(422);
        $this->putJson(self::API . '/income/collections/2026-13', ['invoiced_gross' => '100'])->assertNotFound();
        $this->putJson(self::API . '/income/collections/septiembre', ['invoiced_gross' => '100'])->assertNotFound();
    }

    public function test_the_expected_gross_is_null_when_the_calendar_for_that_year_is_missing(): void
    {
        $this->putJson(self::API . '/income/collections/2031-05', ['invoiced_gross' => '1000'])->assertOk()
            ->assertJsonPath('data.expected_gross', null)->assertJsonPath('data.working_days', null);
    }

    public function test_income_endpoints_are_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API . '/income/projection')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API . '/holidays?year=2026')->assertForbidden();
    }
}
