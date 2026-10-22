<?php

namespace App\Console\Commands;

use App\Services\Statements\PdfExtractionException;
use App\Services\Statements\StatementConfirmationService;
use App\Services\Statements\StatementImportService;
use App\Services\Statements\StatementParseException;
use Illuminate\Console\Command;

class StatementsImport extends Command
{
    protected $signature = 'statements:import
        {files* : PDF de resúmenes (acepta comodines: "Visa-*.pdf"). Solo lee lo que le indiques: no recorre carpetas.}
        {--confirm-clean : Confirma de una vez los que pasan TODOS los controles de integridad}';

    protected $description = 'Lee resúmenes de tarjeta (PDF), los guarda como propuesta y, si se pide, confirma los que cierran. Idempotente.';

    public function handle(StatementImportService $import, StatementConfirmationService $confirm): int
    {
        $files = [];
        foreach ((array) $this->argument('files') as $arg) {
            $found = str_contains($arg, '*') || str_contains($arg, '?') ? (glob($arg) ?: []) : [$arg];
            if ($found === []) {
                $this->warn("Sin coincidencias para: {$arg}");
            }
            $files = array_merge($files, $found);
        }
        $files = array_values(array_unique($files));

        $rows = [];
        $failed = false;
        foreach ($files as $file) {
            try {
                $r = $import->importFile($file);
            } catch (PdfExtractionException|StatementParseException $e) {
                $rows[] = [basename($file), '—', '—', '—', 'ERROR', $e->getMessage()];
                $failed = true;

                continue;
            }

            $s = $r->statement;
            $note = $r->message;
            if ($r->action === 'created' && $this->option('confirm-clean') && $s->checks_ok) {
                $c = $confirm->confirm($s);
                $note = 'Confirmado. Pagos: ' . implode(', ', array_map(fn ($p) => "{$p['currency']} {$p['status']}", $c['payments']))
                    . " · consumos enlazados: {$c['linked_lines']['purchases']} · pagos de resumen enlazados: {$c['linked_lines']['payments']} · compromisos nuevos: {$c['commitments']['created']}";
            } elseif ($r->action === 'created' && ! $s->checks_ok) {
                $note = 'REVISAR: algún control de integridad no cierra (statements:show ' . $s->id . ').';
            }

            $rows[] = [
                basename($file), $s->issuer->label(), $s->closing_on->format('d/m/Y'), $s->due_on->format('d/m/Y'),
                $r->action, $note,
            ];
        }

        $this->table(['Archivo', 'Emisor', 'Cierre', 'Vence', 'Resultado', 'Detalle'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
