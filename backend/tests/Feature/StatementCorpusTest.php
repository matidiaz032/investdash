<?php

namespace Tests\Feature;

use App\Models\CardStatement;
use App\Services\Statements\StatementImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresión contra los resúmenes REALES. Es opt-in porque depende de archivos personales fuera del proyecto y de
 * Python: se activa con la variable de entorno STATEMENTS_CORPUS_DIR (carpeta con Visa-*.pdf, MasterCard-*.pdf, NaranjaX-*.pdf).
 *
 *   STATEMENTS_CORPUS_DIR=C:/Users/Usuario/Downloads php artisan test --filter=StatementCorpusTest
 */
class StatementCorpusTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_real_statement_parses_and_passes_all_its_integrity_checks(): void
    {
        $dir = getenv('STATEMENTS_CORPUS_DIR');
        if (! $dir || ! is_dir($dir) || ! is_file(config('investdash.pdf.python'))) {
            $this->markTestSkipped('Corpus de resúmenes no configurado (STATEMENTS_CORPUS_DIR) o falta Python.');
        }

        $files = array_merge(...array_map(fn ($p) => glob("{$dir}/{$p}") ?: [], ['Visa-*.pdf', 'MasterCard-*.pdf', 'Mastercard-*.pdf', 'NaranjaX-*.pdf']));
        $this->assertNotEmpty($files);

        $import = app(StatementImportService::class);
        $failures = [];
        foreach (array_unique($files) as $file) {
            $r = $import->importFile($file);
            if (! $r->parsed->checksPass()) {
                $failures[] = basename($file) . ': ' . collect($r->parsed->checks)->filter(fn ($c) => ! $c->ok())->pluck('name')->implode('; ');
            }
        }

        $this->assertSame([], $failures, "Resúmenes con controles de integridad en rojo:\n" . implode("\n", $failures));
        $this->assertSame(CardStatement::query()->count(), CardStatement::query()->where('checks_ok', true)->count());
    }
}
