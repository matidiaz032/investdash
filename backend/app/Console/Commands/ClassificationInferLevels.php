<?php

namespace App\Console\Commands;

use App\Domain\Classification\ExpenseKind;
use App\Services\Classification\KindRuleService;
use App\Services\Classification\LevelInference;
use Illuminate\Console\Command;

class ClassificationInferLevels extends Command
{
    protected $signature = 'classification:infer-levels {--dry-run : Solo muestra lo que cambiaría}';

    protected $description = 'Asigna los 5 niveles (comprometido, esencial, ocasional, gustos, excluido) a las categorías y conceptos existentes según su uso. Es un punto de partida: revisalo en Categorías.';

    public function handle(LevelInference $inference, KindRuleService $rules): int
    {
        $rows = array_filter($inference->plan(), fn ($r) => $r['current'] !== $r['level']);
        $label = fn (?string $k) => $k === null ? '—' : ExpenseKind::from($k)->label();

        $this->table(['Categoría', 'Concepto', 'Antes', 'Nivel inferido'], array_map(
            fn ($r) => [$r['category'], $r['concept'] ?? '(toda la categoría)', $label($r['current']), $label($r['level'])],
            array_values($rows),
        ));

        if ($this->option('dry-run')) {
            $this->comment(count($rows) . ' cambios (dry-run: no se guardó nada).');

            return self::SUCCESS;
        }

        $this->info($inference->apply($rules) . ' reglas aplicadas. Revisalas en Presupuesto → Categorías.');

        return self::SUCCESS;
    }
}
