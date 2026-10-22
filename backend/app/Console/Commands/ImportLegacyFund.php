<?php

namespace App\Console\Commands;

use App\Services\Fund\Legacy\LegacyFundImporter;
use App\Services\Fund\Legacy\LegacyImportException;
use App\Services\Fund\Legacy\LegacyStoreSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportLegacyFund extends Command
{
    protected $signature = 'fund:import-legacy {--dry-run : Ejecuta todo y revierte al final, sin dejar cambios}';

    protected $description = 'Migra saldos, aportes y configuración del data/investdash.json a la base (idempotente).';

    // Las dependencias se inyectan en handle(): el contenedor resuelve la interfaz a la implementación bindeada.
    public function handle(LegacyStoreSource $source, LegacyFundImporter $importer): int
    {
        try {
            $store = $source->load();
        } catch (LegacyImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Archivo legacy: rev {$store->rev}, sha256 " . substr($store->sha256, 0, 12) . '…');

        $dry = (bool) $this->option('dry-run');
        DB::beginTransaction();
        try {
            $report = $importer->import($store);
        } catch (LegacyImportException $e) {
            DB::rollBack();
            $this->error('Importación abortada, no se guardó nada: ' . $e->getMessage());

            return self::FAILURE;
        }
        $dry ? DB::rollBack() : DB::commit();

        if ($report->skipped) {
            $this->info('Este archivo ya estaba importado (mismo sha256): no se hizo nada.');
        } else {
            $this->info(($dry ? '[dry-run] ' : '') . "Importados {$report->contributions} aportes y los saldos del fondo.");
        }

        $this->table(
            ['Instrumento', 'Ledger', 'Saldo real', 'Diferencia'],
            collect($report->reconciliation)->map(fn ($r, $key) => [
                $key,
                $r['ledger']->toDecimalString() . ' ' . $r['ledger']->currency->value,
                $r['balance']->toDecimalString(),
                $r['delta']->toDecimalString(),
            ])->values()->all(),
        );
        $this->comment('La diferencia ledger/saldo se informa pero NO se corrige: es una decisión pendiente tuya.');

        if ($report->orphanLegacyIds !== []) {
            $this->warn('Aportes en la base que ya no están en el archivo (no se borran): ' . implode(', ', $report->orphanLegacyIds));
        }

        return self::SUCCESS;
    }
}
