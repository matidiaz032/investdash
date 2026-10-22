<?php

namespace Tests\Unit;

use App\Domain\Calendar\CalendarCoverage;
use App\Domain\Calendar\HolidayProvider;
use App\Domain\Calendar\WorkingDayCalendar;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Services\Income\IncomeCalculator;
use App\Services\Income\IncomeParams;
use App\Support\MoneyPresenter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class IncomeCalendarUnitTest extends TestCase
{
    /** Proveedor en memoria: feriados fijos y cobertura configurable por año. */
    private function provider(array $holidays = [], array $coverage = []): HolidayProvider
    {
        return new class($holidays, $coverage) implements HolidayProvider {
            public function __construct(private array $h, private array $c)
            {
            }

            public function holidaysBetween(string $from, string $to): array
            {
                return array_fill_keys(array_filter($this->h, fn ($d) => $d >= $from && $d <= $to), true);
            }

            public function coverage(int $year): CalendarCoverage
            {
                return $this->c[$year] ?? CalendarCoverage::Official;
            }
        };
    }

    private function calendar(array $holidays = [], array $coverage = []): WorkingDayCalendar
    {
        return new WorkingDayCalendar($this->provider($holidays, $coverage));
    }

    private function params(): IncomeParams
    {
        return new IncomeParams(new Money(4000, Currency::USD), new Money(10000, Currency::USD), new Money(10000, Currency::USD));
    }

    // --- días hábiles

    public function test_counts_monday_to_friday_only(): void
    {
        $this->assertSame(22, $this->calendar()->workingDaysInMonth('2026-09'));   // septiembre 2026: 22 días de semana
        $this->assertSame(23, $this->calendar()->workingDaysInMonth('2026-07'));
    }

    public function test_a_weekday_holiday_subtracts_one_day(): void
    {
        $this->assertSame(21, $this->calendar(['2026-10-12'])->workingDaysInMonth('2026-10')); // lunes
    }

    public function test_a_holiday_on_a_weekend_subtracts_nothing(): void
    {
        // 15-08-2026 y 02-05-2026 son sábado: el mes ya no los contaba.
        $this->assertSame($this->calendar()->workingDaysInMonth('2026-08'), $this->calendar(['2026-08-15'])->workingDaysInMonth('2026-08'));
        $this->assertSame($this->calendar()->workingDaysInMonth('2026-05'), $this->calendar(['2026-05-02'])->workingDaysInMonth('2026-05'));
    }

    public function test_several_holidays_in_the_same_month(): void
    {
        // Noviembre 2026: 21 días de semana menos el lunes 2 y el lunes 9.
        $this->assertSame(19, $this->calendar(['2026-11-02', '2026-11-09'])->workingDaysInMonth('2026-11'));
    }

    public function test_a_holiday_in_another_month_has_no_effect(): void
    {
        $this->assertSame(22, $this->calendar(['2026-10-12', '2026-08-15'])->workingDaysInMonth('2026-09'));
    }

    public function test_leap_february(): void
    {
        $this->assertSame(21, $this->calendar()->workingDaysInMonth('2028-02')); // 29 días, empieza martes
        $this->assertSame(20, $this->calendar()->workingDaysInMonth('2027-02'));
    }

    public function test_lists_the_actual_dates(): void
    {
        $days = $this->calendar(['2027-01-01', '2027-01-06'])->workingDays('2027-01');

        $this->assertCount(19, $days);
        $this->assertSame('2027-01-04', $days[0]);           // el 1 (viernes) es feriado; el 2 y 3 son fin de semana
        $this->assertNotContains('2027-01-06', $days);
    }

    public function test_invalid_month_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->calendar()->workingDaysInMonth('2026-13');
    }

    // --- fórmula de ingreso

    public function test_gross_is_rate_times_days_plus_gratification_plus_commission(): void
    {
        $e = (new IncomeCalculator($this->calendar()))->forWorkMonth('2026-09', $this->params());

        $this->assertSame(22, $e->workingDays);
        $this->assertSame('880.00', $e->base->toDecimalString());
        $this->assertSame('1080.00', $e->gross->toDecimalString());   // = la factura real de septiembre
    }

    public function test_the_income_is_paid_the_following_month_even_across_a_year_end(): void
    {
        $calc = new IncomeCalculator($this->calendar());

        $this->assertSame('2026-10', $calc->forWorkMonth('2026-09', $this->params())->paidMonth);
        $this->assertSame('2027-01', $calc->forWorkMonth('2026-12', $this->params())->paidMonth);
    }

    public function test_conservative_scenario_picks_the_lowest_month(): void
    {
        $calc = new IncomeCalculator($this->calendar(['2026-11-02', '2026-11-09', '2026-12-07', '2026-12-08', '2026-12-25']));

        $s = $calc->conservative('2026-10', 3, $this->params());

        $this->assertSame('2026-11', $s->minimum->workMonth);
        $this->assertSame('960.00', $s->minimum->gross->toDecimalString());
        $this->assertCount(3, $s->estimates);
    }

    public function test_a_tie_goes_to_the_earliest_month(): void
    {
        // Noviembre (19 días) y enero (19 días) empatan: gana el más cercano.
        $calc = new IncomeCalculator($this->calendar(['2026-11-02', '2026-11-09', '2027-01-01', '2027-01-06']));

        $s = $calc->conservative('2026-11', 3, $this->params());

        $this->assertSame('2026-11', $s->minimum->workMonth);
    }

    public function test_months_without_a_calendar_are_skipped_not_guessed(): void
    {
        $calc = new IncomeCalculator($this->calendar([], [2028 => CalendarCoverage::Missing]));

        $s = $calc->conservative('2027-12', 3, $this->params());

        $this->assertSame(['2028-01', '2028-02'], $s->skippedMonths);
        $this->assertCount(1, $s->estimates);
        $this->assertSame('2027-12', $s->minimum->workMonth);
    }

    public function test_all_months_missing_gives_no_minimum(): void
    {
        $calc = new IncomeCalculator($this->calendar([], [2030 => CalendarCoverage::Missing]));

        $s = $calc->conservative('2030-01', 2, $this->params());

        $this->assertNull($s->minimum);
        $this->assertSame(['2030-01', '2030-02'], $s->skippedMonths);
    }

    public function test_it_flags_when_the_result_depends_on_provisional_holidays(): void
    {
        $calc = new IncomeCalculator($this->calendar([], [2027 => CalendarCoverage::Provisional]));

        $this->assertTrue($calc->conservative('2027-01', 2, $this->params())->hasProvisional);
        $this->assertFalse($calc->conservative('2026-01', 2, $this->params())->hasProvisional);
    }

    public function test_horizon_limits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new IncomeCalculator($this->calendar()))->conservative('2026-10', 0, $this->params());
    }

    // --- conversión manual a pesos

    public function test_usd_to_ars_conversion_uses_integer_math(): void
    {
        $ars = MoneyPresenter::convert(new Money(96000, Currency::USD), '1500.5');

        $this->assertSame('1440480.00', $ars->toDecimalString());
        $this->assertSame(Currency::ARS, $ars->currency);
    }

    public function test_rate_with_more_than_four_decimals_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyPresenter::convert(new Money(100, Currency::USD), '1500.12345');
    }
}
