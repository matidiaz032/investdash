<?php

namespace Tests\Feature;

use App\Domain\Classification\ExpenseKind;
use App\Models\Category;
use App\Models\FundBalance;
use App\Models\FundContribution;
use App\Models\FundInstrument;
use App\Models\IncomeCollection;
use App\Models\Setting;
use App\Services\Availability\AvailabilityService;
use App\Services\Classification\KindRuleService;
use App\Services\Commitments\CommitmentService;
use App\Services\Fx\FxUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

/**
 * Mes bajo prueba: septiembre de 2026 (se cobra lo trabajado en agosto). Historial: junio, julio y agosto.
 *
 *   ingreso  USD 1.021,38 × 1.000 = $1.021.380,00      aporte 10% = $102.138,00
 *   comprometido $100.000,00 (Luz)    tarjetas/cuotas $36.707,48 (cuota 11/12)    esencial $200.000,00 (Comida)
 *   libre = 1.021.380,00 − 102.138,00 − 100.000,00 − 36.707,48 − 200.000,00 = $582.534,52
 */
class AvailabilityTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private const MONTH = '2026-09';

    private function scenario(): void
    {
        $rows = [];
        foreach (['2026-06', '2026-07', '2026-08'] as $m) {
            $rows[] = ["{$m}-10", 'Luz', 10_000_000, 'Brubank', 'Services'];
            $rows[] = ["{$m}-12", 'Super', 20_000_000, 'Prex', 'Comida'];
        }
        $this->ledger($rows);
        $this->ledger([['2026-08-31', 'Cierre de ledger', 1, 'Prex', 'Salario']], \App\Domain\Ledger\TransactionKind::Income);       // el ledger llega a fin de agosto (si no, agosto es un mes incompleto)
        $rules = app(KindRuleService::class);
        $rules->set(Category::query()->where('name', 'Services')->firstOrFail(), ExpenseKind::Committed);
        $rules->set(Category::query()->where('name', 'Comida')->firstOrFail(), ExpenseKind::Essential);

        IncomeCollection::query()->create(['work_month' => '2026-08', 'currency' => 'USD', 'received_net_minor' => 102_138]);
        app(CommitmentService::class)->create([
            'name' => 'Posadas', 'kind' => 'installment', 'currency' => 'ARS', 'installment_amount' => '36707.48',
            'total_installments' => 12, 'installment_number' => 10, 'anchor_month' => '2026-08',
        ]);

        $ars = FundInstrument::query()->create(['key' => 'mm', 'name' => 'Money Market', 'short_name' => 'MM', 'platform' => 'x', 'currency' => 'ARS', 'liquidity' => 'immediate']);
        FundBalance::query()->create(['fund_instrument_id' => $ars->id, 'units_minor' => 150_000_000]);
        Setting::put('fund.target_minor', 200_000_000);
        Setting::put('fund.default_invest_pct', '0.1000');
    }

    private function run_(?string $usdArs = '1000', ?string $today = '2026-09-20'): array
    {
        return app(AvailabilityService::class)->forMonth(self::MONTH, $usdArs, $today);
    }

    public function test_it_computes_the_available_from_the_real_sources(): void
    {
        $this->scenario();

        $r = $this->run_();
        $a = $r['availability'];

        $this->assertSame(102_138_000, $a->income);
        $this->assertSame(10_213_800, $a->fundContribution);
        $this->assertSame(10_000_000, $a->committed);
        $this->assertSame(3_670_748, $a->cards);
        $this->assertSame(20_000_000, $a->essential);
        $this->assertSame(58_253_452, $a->available);
        $this->assertSame(['collected', '2026-08'], [$r['income']['source'], $r['income']['work_month']]);
    }

    public function test_the_exchange_rate_changes_only_the_converted_amounts(): void
    {
        $this->scenario();

        $this->assertSame(102_138_000 * 2, $this->run_('2000')['availability']->income);
    }

    public function test_months_without_expenses_do_not_drag_the_average_down(): void
    {
        $this->scenario();       // el ledger solo tiene jun-ago; con MONTH = oct el historial sería jul-sep (sep vacío)

        $r = app(AvailabilityService::class)->forMonth('2026-10', '1000', '2026-10-05');

        $this->assertSame(['2026-08', '2026-07', '2026-06'], $r['history']['months_used']);   // septiembre (vacío) se saltea
        $this->assertSame(10_000_000, $r['availability']->committed);       // 100.000 y no 66.667
    }

    public function test_unclassified_spending_is_counted_as_essential_and_warned(): void
    {
        $this->scenario();
        $this->ledger([['2026-08-15', 'Rara', 3_000_000, 'Prex', 'Otro']]);

        $r = $this->run_();

        $this->assertSame(20_000_000 + 1_000_000, $r['availability']->essential);           // 30.000 / 3 meses, conservador
        $this->assertSame(10_000_000, $r['availability']->committed);                       // no se cuela entre los comprometidos
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'sin clasificar')));
    }

    public function test_spending_in_dollars_is_converted_at_todays_rate_and_flagged_as_approximate(): void
    {
        $this->scenario();
        $this->ledger([['2026-07-05', 'Anthropic', 2_000, 'Prex', 'Comida'], ['2026-08-05', 'Anthropic', 2_000, 'Prex', 'Comida'], ['2026-06-05', 'Anthropic', 2_000, 'Prex', 'Comida']], currency: \App\Domain\Money\Currency::USD);

        $r = $this->run_('1000');

        $this->assertSame(20_000_000 + 2_000_000, $r['availability']->essential);              // USD 20 × 1.000 = $20.000 por mes
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'dólares')));
        $this->assertSame(20_000_000 + 4_000_000, $this->run_('2000')['availability']->essential);          // el tipo de cambio mueve solo la parte en dólares
    }

    public function test_it_alerts_when_there_is_no_fund_contribution_in_the_month(): void
    {
        $this->scenario();
        $this->assertSame(['no_fund_contribution'], array_column($this->run_()['alerts'], 'code'));

        FundContribution::query()->create(['contributed_on' => '2026-09-11', 'income_minor' => 1, 'amount_minor' => 1, 'fx_rate' => 1]);
        $this->assertSame([], $this->run_()['alerts']);
    }

    public function test_no_contribution_alert_for_a_future_month(): void
    {
        $this->scenario();

        $r = app(AvailabilityService::class)->forMonth('2099-01', '1000', '2026-09-20');

        $this->assertNotContains('no_fund_contribution', array_column($r['alerts'], 'code'));
    }

    public function test_a_deficit_raises_an_alert_instead_of_suggesting_options(): void
    {
        $this->scenario();
        $this->ledger([['2026-07-20', 'Alquiler', 300_000_000, 'Brubank', 'Services']]);

        $r = $this->run_();

        $this->assertTrue($r['availability']->deficit);
        $this->assertSame([], $r['availability']->options);
        $this->assertContains('deficit', array_column($r['alerts'], 'code'));
    }

    public function test_an_invoiced_month_without_collection_uses_the_invoice_and_warns_about_the_fee(): void
    {
        $this->scenario();
        IncomeCollection::query()->where('work_month', '2026-08')->update(['received_net_minor' => null, 'invoiced_gross_minor' => 108_000]);

        $r = $this->run_();

        $this->assertSame('invoiced', $r['income']['source']);
        $this->assertSame(108_000_000, $r['availability']->income);          // sin comisión observada, bruto
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'comisión de PayPal')));
    }

    public function test_a_month_without_holiday_calendar_gives_zero_income_with_a_warning_not_a_guess(): void
    {
        $this->scenario();
        IncomeCollection::query()->delete();

        $r = $this->run_();

        $this->assertSame(['none', 0], [$r['income']['source'], $r['availability']->income]);
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'calendario')));
    }

    public function test_without_a_rate_it_fails_with_a_clear_message(): void
    {
        $this->scenario();

        $this->expectException(FxUnavailableException::class);
        $this->run_(null);
    }

    // ---------------------------------------------------------------- API

    public function test_api_returns_breakdown_options_and_sources(): void
    {
        $this->scenario();

        $d = $this->getJson('/api/v1/availability?month=2026-09&usd_ars=1000')->assertOk()->json('data');

        $this->assertSame('582534.52', $d['available']['amount']);
        $this->assertSame('1021380.00', $d['breakdown']['income']['amount']);
        $this->assertSame('102138.00', $d['breakdown']['fund_contribution']['amount']['amount']);
        $this->assertSame(['minimum', 'half_to_fund', 'complete_fund'], array_column($d['options'], 'key'));
        $this->assertSame('collected', $d['sources']['income']['source']);
        $this->assertSame(['buy' => '1000', 'source' => 'override'], ['buy' => $d['sources']['fx']['buy'], 'source' => $d['sources']['fx']['source']]);
        $this->assertSame(['100000.00', '36707.48', '200000.00'], [$d['breakdown']['committed']['amount'], $d['breakdown']['cards']['total']['amount'], $d['breakdown']['essential']['amount']]);
        $this->assertSame(['0.00', '0.00', '582534.52'], [$d['references']['occasional']['amount'], $d['references']['discretionary']['amount'], $d['references']['left_normal']['amount']]);
    }

    public function test_api_without_a_rate_is_a_422_and_validates_input(): void
    {
        $this->scenario();

        $this->getJson('/api/v1/availability?month=2026-09')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'fx:'));
        $this->getJson('/api/v1/availability?month=2026-13&usd_ars=1000')->assertStatus(422);
        $this->getJson('/api/v1/availability?month=2026-09&usd_ars=abc')->assertStatus(422);
    }

    public function test_command_prints_the_available(): void
    {
        $this->scenario();

        $this->artisan('availability:show', ['--month' => self::MONTH, '--usd-ars' => '1000'])
            ->expectsOutputToContain('LIBRE: 582.534,52')
            ->assertSuccessful();
        $this->artisan('availability:show', ['--month' => self::MONTH])->assertFailed();
    }

    public function test_availability_is_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/v1/availability')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->putJson('/api/v1/fx/manual', ['rate' => '1'])->assertForbidden();
    }
}
