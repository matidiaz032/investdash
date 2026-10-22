<?php

namespace Database\Seeders;

use App\Services\Calendar\HolidayImporter;
use Illuminate\Database\Seeder;

/** Carga los calendarios de feriados versionados en database/data/holidays. Idempotente. */
class HolidaySeeder extends Seeder
{
    public function run(HolidayImporter $importer): void
    {
        foreach (glob(database_path('data/holidays/*.json')) ?: [] as $file) {
            $importer->import((string) file_get_contents($file));
        }
    }
}
