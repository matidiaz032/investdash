<?php

namespace Tests\Unit;

use App\Domain\Savings\SavingsCalculator;
use App\Domain\Savings\SavingsEntryType as T;
use PHPUnit\Framework\TestCase;

class SavingsCalculatorTest extends TestCase
{
    private function e(T $type, string $date, int $amount): array
    {
        return ['type' => $type, 'date' => $date, 'amount' => $amount];
    }

    public function test_an_empty_bucket_has_nothing(): void
    {
        $s = (new SavingsCalculator())->summarize([]);

        $this->assertSame([0, 0, null, null, null], [$s->contributed, $s->withdrawn, $s->currentValue, $s->gain, $s->gainPct]);
    }

    public function test_without_a_valuation_it_reports_what_was_contributed_but_invents_no_value(): void
    {
        $s = (new SavingsCalculator())->summarize([$this->e(T::Contribution, '2026-11-01', 100_000), $this->e(T::Contribution, '2026-12-01', 50_000)]);

        $this->assertSame(150_000, $s->contributed);
        $this->assertNull($s->currentValue);
        $this->assertNull($s->gain);
    }

    public function test_value_and_gain_come_from_the_latest_valuation(): void
    {
        $s = (new SavingsCalculator())->summarize([
            $this->e(T::Contribution, '2026-11-01', 100_000),
            $this->e(T::Valuation, '2026-12-01', 112_000),
        ]);

        $this->assertSame([112_000, '2026-12-01', 12_000], [$s->currentValue, $s->valuationDate, $s->gain]);
        $this->assertEqualsWithDelta(0.12, $s->gainPct, 1e-12);
    }

    public function test_a_contribution_after_the_valuation_adds_to_the_value_without_counting_as_gain(): void
    {
        $s = (new SavingsCalculator())->summarize([
            $this->e(T::Contribution, '2026-11-01', 100_000),
            $this->e(T::Valuation, '2026-12-01', 110_000),
            $this->e(T::Contribution, '2026-12-15', 40_000),
        ]);

        $this->assertSame(150_000, $s->currentValue);        // 110.000 tasados + 40.000 aportados después
        $this->assertSame(10_000, $s->gain);                 // 150.000 − 140.000 aportados
    }

    public function test_a_loss_is_negative(): void
    {
        $s = (new SavingsCalculator())->summarize([$this->e(T::Contribution, '2026-11-01', 100_000), $this->e(T::Valuation, '2026-12-01', 80_000)]);

        $this->assertSame([-20_000, -0.2], [$s->gain, $s->gainPct]);
    }

    public function test_withdrawals_reduce_the_value_but_not_the_result(): void
    {
        $s = (new SavingsCalculator())->summarize([
            $this->e(T::Contribution, '2026-11-01', 100_000),
            $this->e(T::Valuation, '2026-12-01', 120_000),
            $this->e(T::Withdrawal, '2026-12-10', 50_000),
        ]);

        $this->assertSame(70_000, $s->currentValue);
        $this->assertSame(20_000, $s->gain);                 // 70.000 + 50.000 retirados − 100.000 aportados: retirar no es perder
    }

    public function test_only_the_latest_valuation_counts(): void
    {
        $s = (new SavingsCalculator())->summarize([
            $this->e(T::Contribution, '2026-11-01', 100_000),
            $this->e(T::Valuation, '2026-11-15', 90_000),
            $this->e(T::Valuation, '2026-12-01', 105_000),
        ]);

        $this->assertSame([105_000, '2026-12-01'], [$s->currentValue, $s->valuationDate]);
    }
}
