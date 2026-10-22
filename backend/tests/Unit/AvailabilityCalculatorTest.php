<?php

namespace Tests\Unit;

use App\Domain\Availability\AvailabilityCalculator;
use App\Domain\Availability\AvailabilityInput;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AvailabilityCalculatorTest extends TestCase
{
    private function input(array $o = []): AvailabilityInput
    {
        return new AvailabilityInput(
            income: $o['income'] ?? 100_000_000,            // $1.000.000,00
            fundPct: $o['pct'] ?? 0.10,
            committed: $o['committed'] ?? 30_000_000,
            cards: $o['cards'] ?? 10_000_000,
            essential: $o['essential'] ?? 0,
            occasional: $o['occasional'] ?? 5_000_000,
            discretionary: $o['discretionary'] ?? 15_000_000,
            fundCurrent: $o['current'] ?? 150_000_000,
            fundTarget: $o['target'] ?? 200_000_000,
        );
    }

    public function test_available_is_income_minus_fund_committed_cards_and_essential(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        $this->assertSame(10_000_000, $a->fundContribution);                // 10% del ingreso
        $this->assertSame(50_000_000, $a->available);                       // 1.000.000 − 100.000 − 300.000 − 100.000 − 0
        $this->assertFalse($a->deficit);
    }

    public function test_essential_is_subtracted_from_the_available(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input(['essential' => 12_000_000]));

        $this->assertSame(38_000_000, $a->available);
    }

    public function test_occasional_and_discretionary_are_references_not_deductions(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        $this->assertSame(50_000_000, $a->available);                       // ni ocasional ni gustos se restan del libre
        $this->assertSame([5_000_000, 15_000_000], [$a->occasional, $a->discretionary]);
        $this->assertSame(30_000_000, $a->leftNormal);                      // …se informa cuánto queda si se gastan como siempre
    }

    public function test_cutting_the_treats_is_what_separates_the_free_amount_from_the_normal_one(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        $this->assertSame($a->occasional + $a->discretionary, $a->available - $a->leftNormal);
    }

    public function test_options_never_send_more_to_the_fund_than_it_is_missing(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        // Falta 500.000; el aporte mínimo ya cubre 100.000 → quedan 400.000 por completar.
        $this->assertSame(50_000_000, $a->fundGap);
        $o = array_column($a->options, null, 'key');
        $this->assertSame([0, 50_000_000], [$o['minimum']['extra_to_fund'], $o['minimum']['free']]);
        $this->assertSame([25_000_000, 25_000_000], [$o['half_to_fund']['extra_to_fund'], $o['half_to_fund']['free']]);
        $this->assertSame([40_000_000, 10_000_000], [$o['complete_fund']['extra_to_fund'], $o['complete_fund']['free']]);
    }

    public function test_every_option_adds_up_to_the_available(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        foreach ($a->options as $o) {
            $this->assertSame($a->available, $o['extra_to_fund'] + $o['free'], $o['key']);
        }
    }

    public function test_a_full_fund_gets_no_extra_and_offers_the_higher_risk_savings_instead(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input(['current' => 200_000_000]));

        $this->assertSame(0, $a->fundGap);
        $this->assertSame(0, $a->monthsToTargetAtMinimum);
        $this->assertSame(['keep_free', 'half_to_savings', 'all_to_savings'], array_column($a->options, 'key'));
        $this->assertSame([0, 0, 0], array_column($a->options, 'extra_to_fund'));
        $this->assertSame([0, 25_000_000, 50_000_000], array_column($a->options, 'extra_to_savings'));
        foreach ($a->options as $o) {
            $this->assertSame($a->available, $o['extra_to_fund'] + $o['extra_to_savings'] + $o['free'], $o['key']);
        }
    }

    public function test_savings_are_not_offered_while_the_fund_is_still_short(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        $this->assertSame([0, 0, 0], array_column($a->options, 'extra_to_savings'));
        $this->assertNotContains('all_to_savings', array_column($a->options, 'key'));
    }

    public function test_the_fund_completing_this_month_with_the_minimum_contribution_also_counts_as_complete(): void
    {
        // Falta 100.000 y el aporte de este mes es justo 100.000 (10% de 1.000.000): el fondo queda completo.
        $a = (new AvailabilityCalculator())->calculate($this->input(['current' => 190_000_000]));

        $this->assertContains('all_to_savings', array_column($a->options, 'key'));
    }

    public function test_without_a_fund_target_loaded_savings_are_not_offered(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input(['target' => 0, 'current' => 0]));

        $this->assertNotContains('all_to_savings', array_column($a->options, 'key'));
    }

    public function test_months_to_target_at_the_minimum_contribution(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input());

        $this->assertSame(5, $a->monthsToTargetAtMinimum);                  // faltan 500.000 a 100.000 por mes
        $this->assertNull((new AvailabilityCalculator())->calculate($this->input(['income' => 0]))->monthsToTargetAtMinimum);   // sin aporte no hay fecha
    }

    public function test_a_negative_result_is_flagged_as_deficit_with_no_options(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input(['committed' => 95_000_000]));

        $this->assertTrue($a->deficit);
        $this->assertLessThan(0, $a->available);
        $this->assertSame([], $a->options);
    }

    public function test_exactly_zero_is_not_a_deficit(): void
    {
        $a = (new AvailabilityCalculator())->calculate($this->input(['committed' => 80_000_000, 'cards' => 10_000_000]));

        $this->assertSame([0, false, []], [$a->available, $a->deficit, $a->options]);
    }

    public function test_invalid_inputs_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AvailabilityCalculator())->calculate($this->input(['pct' => 1.5]));
    }

    public function test_negative_amounts_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AvailabilityCalculator())->calculate($this->input(['committed' => -1]));
    }
}
