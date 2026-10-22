<?php

namespace App\Services\Income;

use App\Domain\Calendar\CalendarCoverage;
use App\Domain\Calendar\WorkingDayCalendar;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Ingreso bruto por mes trabajado:  tarifa × días hábiles + gratificación + comisión.
 *
 * Sale del calendario de España/Madrid (no del argentino). Si para un año no hay calendario completo,
 * ese mes NO se estima: devolver un número con feriados adivinados sería peor que no devolver nada.
 *
 * Escenario conservador: de un horizonte de meses se toma el de menor ingreso (a igualdad, el más
 * cercano). Con ese se presupuesta.
 */
final class IncomeCalculator
{
    public function __construct(private readonly WorkingDayCalendar $calendar)
    {
    }

    public function forWorkMonth(string $month, IncomeParams $p): IncomeEstimate
    {
        $days = $this->calendar->workingDaysInMonth($month);
        $base = new Money($p->ratePerDay->minor * $days, Currency::USD);

        return new IncomeEstimate(
            workMonth: $month,
            paidMonth: self::addMonths($month, 1),
            workingDays: $days,
            base: $base,
            gratification: $p->gratification,
            commission: $p->commission,
            gross: $base->plus($p->gratification)->plus($p->commission),
            coverage: $this->calendar->coverage($month),
        );
    }

    public function conservative(string $fromMonth, int $months, IncomeParams $p): ConservativeScenario
    {
        if ($months < 1 || $months > 60) {
            throw new InvalidArgumentException('El horizonte debe estar entre 1 y 60 meses.');
        }

        $estimates = [];
        $skipped = [];
        $minimum = null;
        $provisional = false;

        for ($i = 0; $i < $months; $i++) {
            $month = self::addMonths($fromMonth, $i);
            if ($this->calendar->coverage($month) === CalendarCoverage::Missing) {
                $skipped[] = $month;

                continue;
            }
            $e = $this->forWorkMonth($month, $p);
            $estimates[] = $e;
            $provisional = $provisional || $e->coverage === CalendarCoverage::Provisional;
            if ($minimum === null || $e->gross->minor < $minimum->gross->minor) { // '<' estricto: en empate gana el más cercano
                $minimum = $e;
            }
        }

        return new ConservativeScenario($estimates, $minimum, $skipped, $provisional);
    }

    public static function addMonths(string $month, int $n): string
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException("Mes inválido '{$month}' (se espera AAAA-MM).");
        }

        return (new DateTimeImmutable("{$month}-01"))->modify(sprintf('%+d months', $n))->format('Y-m');
    }
}
