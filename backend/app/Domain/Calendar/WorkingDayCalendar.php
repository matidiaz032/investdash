<?php

namespace App\Domain\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Cuenta días hábiles: de lunes a viernes, sin los feriados que aporte el HolidayProvider.
 *
 * Detalles que importan:
 *  - Un feriado que cae sábado o domingo NO resta nada (ya no era día hábil). Por eso el 2 de mayo
 *    y el 15 de agosto de 2026 no cambian el resultado.
 *  - Si la misma fecha figura en dos capas (Comunidad y ciudad) cuenta una sola vez: el proveedor
 *    devuelve un conjunto, no una lista.
 *  - Lógica pura: no sabe de bases de datos ni de fuentes.
 */
final class WorkingDayCalendar
{
    public function __construct(private readonly HolidayProvider $holidays)
    {
    }

    public function workingDaysInMonth(string $month): int
    {
        return count($this->workingDays($month));
    }

    /** @return list<string> fechas (Y-m-d) hábiles del mes, en orden */
    public function workingDays(string $month): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException("Mes inválido '{$month}' (se espera AAAA-MM).");
        }

        $start = new DateTimeImmutable("{$month}-01");
        $end = $start->modify('last day of this month');
        $holidays = $this->holidays->holidaysBetween($start->format('Y-m-d'), $end->format('Y-m-d'));

        $days = [];
        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            $iso = $d->format('Y-m-d');
            if ((int) $d->format('N') >= 6 || isset($holidays[$iso])) {
                continue;
            }
            $days[] = $iso;
        }

        return $days;
    }

    public function coverage(string $month): CalendarCoverage
    {
        return $this->holidays->coverage((int) substr($month, 0, 4));
    }
}
