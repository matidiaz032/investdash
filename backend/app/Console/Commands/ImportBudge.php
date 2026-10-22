<?php

namespace App\Console\Commands;

use App\Services\Budge\BudgeImportService;
use App\Services\Ledger\SourceFormatException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportBudge extends Command
{
    protected $signature = 'ledger:import-budge
        {path : CSV exportado desde Budge}
        {--exported-on= : Fecha de exportación AAAA-MM-DD (por defecto, la del timestamp del nombre del archivo)}
        {--dry-run : Ejecuta todo y revierte, sin dejar cambios}';

    protected $description = 'Importa un CSV de Budge (transacciones, saldos y metas). Idempotente: reimportar no duplica.';

    public function handle(BudgeImportService $service): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path)) {
            $this->error("No existe el archivo: {$path}");

            return self::FAILURE;
        }

        $exportedOn = $this->option('exported-on') ?: $this->exportDateFromFilename($path);
        if ($exportedOn === null) {
            $this->error('No pude deducir la fecha de exportación del nombre del archivo. Pasala con --exported-on=AAAA-MM-DD.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        DB::beginTransaction();
        try {
            $r = $service->import((string) file_get_contents($path), $exportedOn);
        } catch (SourceFormatException $e) {
            DB::rollBack();
            $this->error('Archivo inválido, no se importó nada: ' . $e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $dry ? DB::rollBack() : DB::commit();

        $l = $r->ledger;
        $this->line("Período {$r->periodFrom} → {$r->periodTo} · exportado el {$exportedOn}");
        if ($l->batchAlreadyImported) {
            $this->info('Este archivo ya estaba importado: no se hizo nada.');
        } else {
            $this->info(($dry ? '[dry-run] ' : '') . "Transacciones: {$l->new} nuevas, {$l->duplicate} ya existían. Transferencias excluidas: {$r->transfersExcluded}. Cuentas: {$r->accountsRecorded}. Metas: {$r->goalsRecorded}.");
        }
        $this->line("Conversiones USD↔ARS nuevas registradas: {$r->conversionsNew}.");
        foreach ($r->warnings as $w) {
            $this->warn($w);
        }

        // Los ingresos recién importados pueden ser cobros de Kunn: se reflejan en income_collections.
        if (! $dry) {
            $this->call('income:sync-collections');
            // Ledger nuevo puede resolver pagos de resúmenes que estaban pendientes o sin encontrar.
            $this->call('statements:rematch');
        }

        return self::SUCCESS;
    }

    /** Budge nombra el archivo "budge-<desde>-<hasta>_<epoch en milisegundos>.csv". */
    private function exportDateFromFilename(string $path): ?string
    {
        if (! preg_match('/_(\d{13})\.csv$/i', basename($path), $m)) {
            return null;
        }

        return CarbonImmutable::createFromTimestampMs((int) $m[1], 'America/Argentina/Buenos_Aires')->toDateString();
    }
}
