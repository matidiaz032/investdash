<?php

namespace App\Domain\Calendar;

/**
 * De dónde salen los feriados. Es una interfaz para que el cálculo de días hábiles no dependa de la
 * base de datos: en producción lee las tablas, en tests se inyecta un conjunto de fechas en memoria.
 */
interface HolidayProvider
{
    /**
     * @return array<string, true> fechas (Y-m-d) feriadas entre $from y $to inclusive, como conjunto
     */
    public function holidaysBetween(string $from, string $to): array;

    public function coverage(int $year): CalendarCoverage;
}
