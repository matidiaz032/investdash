<?php

namespace App\Console\Commands;

use App\Services\Ledger\LedgerImporter;
use App\Services\Ledger\NotionBootstrapParser;
use App\Services\Ledger\SourceFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportNotionBootstrap extends Command
{
    protected $signature = 'ledger:import-notion-bootstrap {path : Archivo de bootstrap} {--dry-run : Ejecuta y revierte, sin dejar cambios}';

    protected $description = 'Carga los gastos históricos (abril-octubre 2026) exportados de Notion. Idempotente.';

    public function handle(NotionBootstrapParser $parser, LedgerImporter $importer): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path)) {
            $this->error("No existe el archivo: {$path}");

            return self::FAILURE;
        }

        try {
            $batches = $parser->parse((string) file_get_contents($path));
        } catch (SourceFormatException $e) {
            $this->error('Formato inválido, no se importó nada: ' . $e->getMessage());

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        DB::beginTransaction();
        $table = [];
        try {
            foreach ($batches as ['meta' => $meta, 'rows' => $rows]) {
                $r = $importer->import($meta, $rows);
                $table[] = [$r->label, $r->total, $r->new, $r->duplicate, $r->batchAlreadyImported ? 'sí (omitido)' : 'no'];
            }
        } catch (\Throwable $e) {
            DB::rollBack(); // cualquier fallo deja la base como estaba
            throw $e;
        }
        $dry ? DB::rollBack() : DB::commit();

        $this->table(['Lote', 'Filas', 'Nuevas', 'Duplicadas', 'Ya importado'], $table);
        $this->info($dry ? '[dry-run] No se guardó nada.' : 'Listo.');

        return self::SUCCESS;
    }
}
