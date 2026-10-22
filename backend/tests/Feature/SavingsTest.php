<?php

namespace Tests\Feature;

use App\Domain\Savings\SavingsEntryType;
use App\Models\FundBalance;
use App\Models\FundInstrument;
use App\Models\FxRate;
use App\Models\SavingsEntry;
use App\Models\Setting;
use App\Services\Savings\SavingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SavingsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/savings';

    private function fund(int $balanceMinor, int $targetMinor): void
    {
        $i = FundInstrument::query()->create(['key' => 'mm', 'name' => 'MM', 'short_name' => 'MM', 'platform' => 'x', 'currency' => 'ARS', 'liquidity' => 'immediate']);
        FundBalance::query()->create(['fund_instrument_id' => $i->id, 'units_minor' => $balanceMinor]);
        Setting::put('fund.target_minor', $targetMinor);
        FxRate::query()->create(['rate_date' => '2026-10-22', 'source' => 'manual', 'buy' => 1550, 'sell' => 1550]);
    }

    private function add(SavingsEntryType $t, string $date, int $minor): array
    {
        return app(SavingsService::class)->add($t, $date, $minor, null, '2026-12-31');
    }

    // ---------------------------------------------------------------- servicio

    public function test_contributions_a_valuation_and_the_summary(): void
    {
        $this->fund(300_000, 200_000);
        $this->add(SavingsEntryType::Contribution, '2026-11-01', 100_000);
        $this->add(SavingsEntryType::Valuation, '2026-12-01', 110_000);

        $s = app(SavingsService::class)->summary();

        $this->assertSame([100_000, 110_000, 10_000], [$s->contributed, $s->currentValue, $s->gain]);
    }

    public function test_contributing_with_an_incomplete_fund_is_allowed_but_warned(): void
    {
        $this->fund(100_000, 200_000);

        $r = $this->add(SavingsEntryType::Contribution, '2026-11-01', 5_000);

        $this->assertNotEmpty($r['warnings']);
        $this->assertStringContainsString('fondo de emergencia', $r['warnings'][0]);
        $this->assertSame(1, SavingsEntry::query()->count());              // no se bloquea: es su plata
    }

    public function test_no_warning_once_the_fund_reached_its_target(): void
    {
        $this->fund(200_000, 200_000);

        $this->assertSame([], $this->add(SavingsEntryType::Contribution, '2026-11-01', 5_000)['warnings']);
    }

    public function test_without_an_exchange_rate_it_says_it_could_not_check_instead_of_failing(): void
    {
        $r = $this->add(SavingsEntryType::Contribution, '2026-11-01', 5_000);

        $this->assertStringContainsString('cotización', $r['warnings'][0]);
        $this->assertSame(1, SavingsEntry::query()->count());
    }

    public function test_you_cannot_withdraw_more_than_there_is(): void
    {
        $this->fund(300_000, 200_000);
        $this->add(SavingsEntryType::Contribution, '2026-11-01', 100_000);

        $this->add(SavingsEntryType::Withdrawal, '2026-11-02', 100_000);       // exactamente todo: se puede
        $this->expectException(InvalidArgumentException::class);
        $this->add(SavingsEntryType::Withdrawal, '2026-11-03', 1);
    }

    public function test_the_withdrawal_limit_uses_the_valuation_when_there_is_one(): void
    {
        $this->fund(300_000, 200_000);
        $this->add(SavingsEntryType::Contribution, '2026-11-01', 100_000);
        $this->add(SavingsEntryType::Valuation, '2026-11-20', 150_000);

        $this->add(SavingsEntryType::Withdrawal, '2026-11-21', 150_000);       // vale 150.000: se puede sacar todo

        $this->assertSame(0, app(SavingsService::class)->summary()->currentValue);
    }

    public function test_invalid_entries_are_refused(): void
    {
        foreach ([
            [SavingsEntryType::Contribution, '2026-11-01', 0],
            [SavingsEntryType::Contribution, '2026-11-01', -5],
            [SavingsEntryType::Valuation, '2026-11-01', -1],
            [SavingsEntryType::Contribution, '2027-06-01', 10],           // futura (hoy = 2026-12-31 en el test)
            [SavingsEntryType::Contribution, 'ayer', 10],
        ] as [$t, $d, $m]) {
            try {
                $this->add($t, $d, $m);
                $this->fail("Aceptó {$t->value} {$d} {$m}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, SavingsEntry::query()->count());
    }

    public function test_a_valuation_of_zero_is_valid_a_total_loss(): void
    {
        $this->fund(300_000, 200_000);
        $this->add(SavingsEntryType::Contribution, '2026-11-01', 100_000);
        $this->add(SavingsEntryType::Valuation, '2026-11-20', 0);

        $this->assertSame(-100_000, app(SavingsService::class)->summary()->gain);
    }

    // ---------------------------------------------------------------- API

    public function test_api_records_lists_and_deletes(): void
    {
        $this->fund(300_000, 200_000);

        $this->postJson(self::API . '/entries', ['type' => 'contribution', 'date' => '2026-01-10', 'amount' => '1000.50', 'note' => 'primer aporte'])
            ->assertCreated()->assertJsonPath('meta.warnings', []);
        $id = $this->postJson(self::API . '/entries', ['type' => 'valuation', 'date' => '2026-02-20', 'amount' => '1100'])->json('data.id');

        $d = $this->getJson(self::API)->assertOk()->json('data');

        $this->assertSame('1000.50', $d['contributed']['amount']);
        $this->assertSame('1100.00', $d['current_value']['amount']);
        $this->assertSame('99.50', $d['gain']['amount']);
        $this->assertSame(9.95, $d['gain_pct']);
        $this->assertSame(['valuation', 'contribution'], array_column($d['entries'], 'type'));      // más nuevo primero

        $this->deleteJson(self::API . "/entries/{$id}")->assertNoContent();
        $this->assertNull($this->getJson(self::API)->json('data.current_value'));
        $this->deleteJson(self::API . "/entries/{$id}")->assertNotFound();
    }

    public function test_api_validation(): void
    {
        $this->postJson(self::API . '/entries', [])->assertStatus(422);
        $this->postJson(self::API . '/entries', ['type' => 'compra', 'date' => '2026-01-10', 'amount' => '10'])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->postJson(self::API . '/entries', ['type' => 'contribution', 'date' => '2026-01-10', 'amount' => '10,5'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson(self::API . '/entries', ['type' => 'contribution', 'date' => '2099-01-01', 'amount' => '10'])->assertStatus(422)->assertJsonPath('message', 'La fecha no puede ser futura.');
        $this->postJson(self::API . '/entries', ['type' => 'withdrawal', 'date' => '2026-01-10', 'amount' => '10'])->assertStatus(422);
        $this->assertSame(0, SavingsEntry::query()->count());
    }

    public function test_savings_is_local_only(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(self::API)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson(self::API . '/entries', [])->assertForbidden();
    }

    // ---------------------------------------------------------------- comandos

    public function test_commands(): void
    {
        $this->fund(300_000, 200_000);

        $this->artisan('savings:add', ['type' => 'contribution', 'amount' => '1000', '--date' => '2026-01-10'])->assertSuccessful();
        $this->artisan('savings:add', ['type' => 'valuation', 'amount' => '1100', '--date' => '2026-02-20'])->assertSuccessful();
        $this->artisan('savings:show')->expectsOutputToContain('1.100,00')->assertSuccessful();
        $this->artisan('savings:add', ['type' => 'regalo', 'amount' => '1'])->assertFailed();
        $this->artisan('savings:add', ['type' => 'withdrawal', 'amount' => '999999'])->expectsOutputToContain('más de lo que hay')->assertFailed();
    }
}
