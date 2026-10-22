<?php

namespace App\Console\Commands;

use App\Domain\Budge\ConversionExtractor;
use App\Services\Budge\BudgeCsvParser;
use App\Services\Fx\FxConversionRecorder;
use App\Services\Ledger\SourceFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FxImportConversions extends Command
{
    protected $signature = 'fx:import-conversions
        {files* : CSV de Budge (acepta comodines)}
        {--dry-run : Solo muestra las conversiones encontradas, sin guardar}';

    protected $description = 'Saca de los CSV de Budge las conversiones USD↔ARS reales (cotización históricamente aplicada). Idempotente.';

    public function handle(BudgeCsvParser $parser, ConversionExtractor $extractor, FxConversionRecorder $recorder): int
    {
        $files = [];
        foreach ((array) $this->argument('files') as $pattern) {
            $files = array_merge($files, glob($pattern) ?: (is_file($pattern) ? [$pattern] : []));
        }
        $files = array_values(array_unique($files));
        if ($files === []) {
            $this->warn('Sin coincidencias: no se leyó ningún archivo.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($files as $file) {
            try {
                $export = $parser->parse((string) file_get_contents($file));
            } catch (SourceFormatException $e) {
                $this->error(basename($file) . ': ' . $e->getMessage());
                $failed = true;

                continue;
            }

            if ($this->option('dry-run')) {
                $found = $extractor->extract($export);
                $this->line(basename($file) . ': ' . count($found['conversions']) . ' conversión(es)');
                foreach ($found['conversions'] as $c) {
                    $this->line("  {$c->date}  {$c->fromAccount} → {$c->toAccount}  {$c->from->toDecimalString()} {$c->from->currency->value} → {$c->to->toDecimalString()} {$c->to->currency->value}  @ {$c->rate()}");
                }
                $warnings = $found['warnings'];
            } else {
                $r = DB::transaction(fn () => $recorder->record($export));
                $this->line(basename($file) . ": {$r['new']} nuevas, {$r['existing']} ya estaban.");
                $warnings = $r['warnings'];
            }
            foreach ($warnings as $w) {
                $this->warn("  {$w}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
