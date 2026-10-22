<?php

namespace App\Services\Calendar;

use App\Domain\Calendar\CalendarCoverage;
use App\Domain\Calendar\HolidayProvider;
use Illuminate\Support\Facades\DB;

/** Lee los feriados de las tablas holiday_calendars / holidays. */
final class DbHolidayProvider implements HolidayProvider
{
    /** Capas que tienen que estar cargadas para dar un año por cubierto. */
    public const REQUIRED_SCOPES = ['region', 'city'];

    public function holidaysBetween(string $from, string $to): array
    {
        $set = [];
        foreach (DB::table('holidays')->whereBetween('date', [$from, $to])->pluck('date') as $date) {
            $set[substr((string) $date, 0, 10)] = true; // unión de capas: la misma fecha cuenta una vez
        }

        return $set;
    }

    public function coverage(int $year): CalendarCoverage
    {
        $rows = DB::table('holiday_calendars')->where('year', $year)->pluck('status', 'scope');

        foreach (self::REQUIRED_SCOPES as $scope) {
            if (! isset($rows[$scope])) {
                return CalendarCoverage::Missing;
            }
        }

        return $rows->contains('provisional') ? CalendarCoverage::Provisional : CalendarCoverage::Official;
    }
}
