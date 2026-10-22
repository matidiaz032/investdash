<?php

namespace App\Console\Commands;

use App\Services\Calendar\HolidayFormatException;
use App\Services\Calendar\HolidayImporter;
use Illuminate\Console\Command;

class HolidaysImport extends Command
{
    protected $signature = 'holidays:import {path? : Archivo JSON (por defecto, todos los de database/data/holidays)}';

    protected $description = 'Carga calendarios de feriados (con su fuente oficial) desde archivos JSON. Idempotente.';

    public function handle(HolidayImporter $importer): int
    {
        $path = $this->argument('path');
        $files = $path !== null ? [$path] : glob(database_path('data/holidays/*.json'));
        if ($files === [] || $files === false) {
            $this->error('No hay archivos de feriados para importar.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($files as $file) {
            if (! is_file($file)) {
                $this->error("No existe: {$file}");

                return self::FAILURE;
            }
            try {
                foreach ($importer->import((string) file_get_contents($file)) as $r) {
                    $rows[] = [basename($file), $r['year'], $r['scope'], $r['days'], $r['action']];
                }
            } catch (HolidayFormatException $e) {
                $this->error(basename($file) . ': ' . $e->getMessage());

                return self::FAILURE;
            }
        }

        $this->table(['Archivo', 'Año', 'Capa', 'Fechas', 'Resultado'], $rows);

        return self::SUCCESS;
    }
}
