<?php

namespace Tests\Unit;

use App\Domain\Calendar\Month;
use App\Domain\Commitments\InstallmentPlan;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class InstallmentPlanTest extends TestCase
{
    private function plan(int $minor = 3670748, int $total = 12, int $number = 10, string $month = '2026-08', ?string $cancelled = null, Currency $cur = Currency::ARS): InstallmentPlan
    {
        return new InstallmentPlan(new Money($minor, $cur), $total, $number, $month, $cancelled);
    }

    // --- Month

    public function test_month_arithmetic_crosses_year_boundaries_both_ways(): void
    {
        $this->assertSame('2027-01', Month::add('2026-12', 1));
        $this->assertSame('2025-12', Month::add('2026-01', -1));
        $this->assertSame('2025-11', Month::add('2026-08', -9));
        $this->assertSame(14, Month::diff('2025-11', '2027-01'));
        $this->assertSame(-3, Month::diff('2026-08', '2026-05'));
    }

    public function test_invalid_months_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Month::add('2026-13', 1);
    }

    // --- el caso real: Posadas Refrigeración, cuota 10/12 en el vencimiento de agosto de 2026

    public function test_the_anchor_reproduces_the_real_purchase_dates(): void
    {
        $posadas = $this->plan();   // compra del 06/10/25 → 1.ª cuota en el vencimiento de noviembre de 2025

        $this->assertSame('2025-11', $posadas->startMonth());
        $this->assertSame('2026-10', $posadas->endMonth());
        $this->assertSame('2026-11', $posadas->freeFromMonth());

        $anyway = $this->plan(1879500, 12, 8);   // compra del 01/12/25 → 1.ª cuota en enero de 2026
        $this->assertSame('2026-01', $anyway->startMonth());
        $this->assertSame('2026-12', $anyway->endMonth());
        $this->assertSame('2027-01', $anyway->freeFromMonth());
    }

    public function test_number_at_each_month(): void
    {
        $p = $this->plan();

        $this->assertNull($p->numberAt('2025-10'));      // antes de la primera
        $this->assertSame(1, $p->numberAt('2025-11'));
        $this->assertSame(10, $p->numberAt('2026-08'));  // el ancla
        $this->assertSame(12, $p->numberAt('2026-10'));
        $this->assertNull($p->numberAt('2026-11'));      // ya terminó
    }

    public function test_installments_list_matches_the_schedule(): void
    {
        $all = $this->plan()->installments();

        $this->assertCount(12, $all);
        $this->assertSame(['2025-11', 1], [$all[0]->month, $all[0]->number]);
        $this->assertSame(['2026-10', 12], [$all[11]->month, $all[11]->number]);
        $this->assertSame('36707.48', $all[5]->amount->toDecimalString());
    }

    // --- pagadas / restantes: la cuota del mes de referencia cuenta como pendiente

    public function test_paid_and_remaining_around_the_anchor(): void
    {
        $p = $this->plan();

        $this->assertSame([9, 3], [$p->paidAsOf('2026-08'), $p->remainingAsOf('2026-08')]);   // la 10 vence en agosto: pendiente
        $this->assertSame([10, 2], [$p->paidAsOf('2026-09'), $p->remainingAsOf('2026-09')]);
        $this->assertSame([11, 1], [$p->paidAsOf('2026-10'), $p->remainingAsOf('2026-10')]);
        $this->assertSame([12, 0], [$p->paidAsOf('2026-11'), $p->remainingAsOf('2026-11')]);
    }

    public function test_remaining_can_exclude_the_installment_due_this_month(): void
    {
        $p = $this->plan();

        $this->assertSame(1, $p->remainingAsOf('2026-10', includeCurrent: true));
        $this->assertSame(0, $p->remainingAsOf('2026-10', includeCurrent: false));
        $this->assertSame(0, $p->remainingAsOf('2026-11', includeCurrent: false));   // sin cuota ese mes: no resta de más
    }

    public function test_before_the_start_nothing_is_paid_and_everything_remains(): void
    {
        $p = $this->plan();

        $this->assertSame([0, 12], [$p->paidAsOf('2025-01'), $p->remainingAsOf('2025-01')]);
    }

    public function test_long_after_the_end_everything_is_paid(): void
    {
        $this->assertSame([12, 0], [$this->plan()->paidAsOf('2030-01'), $this->plan()->remainingAsOf('2030-01')]);
    }

    public function test_remaining_total_and_total_cost(): void
    {
        $p = $this->plan();

        $this->assertSame('73414.96', $p->remainingTotalAsOf('2026-09')->toDecimalString());   // 2 cuotas × 36.707,48
        $this->assertSame('440489.76', $p->totalCost()->toDecimalString());                     // 12 cuotas
    }

    public function test_state_as_of(): void
    {
        $p = $this->plan();

        $this->assertSame('upcoming', $p->stateAsOf('2025-10'));
        $this->assertSame('active', $p->stateAsOf('2025-11'));
        $this->assertSame('active', $p->stateAsOf('2026-10'));
        $this->assertSame('finished', $p->stateAsOf('2026-11'));
    }

    // --- cancelación / pago anticipado

    public function test_cancelling_early_shortens_the_plan(): void
    {
        $p = $this->plan(cancelled: '2026-10');   // la cuota de octubre ya no se cobra

        $this->assertSame(11, $p->lastNumber());
        $this->assertSame('2026-09', $p->endMonth());
        $this->assertSame('2026-10', $p->freeFromMonth());
        $this->assertTrue($p->isCancelledEarly());
        $this->assertNull($p->numberAt('2026-10'));
        $this->assertSame('403782.28', $p->totalCost()->toDecimalString());                     // 11 cuotas × 36.707,48
    }

    public function test_cancelling_after_the_natural_end_changes_nothing(): void
    {
        $p = $this->plan(cancelled: '2027-06');

        $this->assertSame(12, $p->lastNumber());
        $this->assertFalse($p->isCancelledEarly());
    }

    public function test_cannot_cancel_before_an_installment_already_recorded_as_charged(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->plan(cancelled: '2026-08');   // la cuota 10 ya se cobró en agosto
    }

    // --- validaciones y otras monedas

    public function test_incoherent_plans_are_rejected(): void
    {
        foreach ([
            [0, 12, 1, '2026-08'], [100, 0, 1, '2026-08'], [100, 12, 13, '2026-08'], [100, 12, 0, '2026-08'], [100, 12, 1, '2026-13'], [-5, 12, 1, '2026-08'],
        ] as [$minor, $total, $number, $month]) {
            try {
                $this->plan($minor, $total, $number, $month);
                $this->fail('Tenía que rechazar el plan.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_single_installment_plan(): void
    {
        $p = $this->plan(10000, 1, 1, '2026-12');

        $this->assertSame(['2026-12', '2026-12', '2027-01'], [$p->startMonth(), $p->endMonth(), $p->freeFromMonth()]);
    }

    public function test_works_in_dollars_too(): void
    {
        $p = $this->plan(2000, 6, 2, '2026-10', cur: Currency::USD);

        $this->assertSame('120.00', $p->totalCost()->toDecimalString());
        $this->assertSame(Currency::USD, $p->remainingTotalAsOf('2026-10')->currency);
    }
}
