<?php

namespace App\Console\Commands;

use App\Domain\Classification\ExpenseKind;
use App\Models\Category;
use App\Services\Classification\KindRuleService;
use Illuminate\Console\Command;

class ClassificationMark extends Command
{
    protected $signature = 'classification:mark
        {category : Nombre de la categoría}
        {kind : committed | essential | occasional | discretionary | excluded | clear}
        {--concept= : Concepto dentro de la categoría (si se omite, vale para toda la categoría)}';

    protected $description = 'Marca una categoría o un concepto con uno de los 5 niveles (o quita la marca con "clear").';

    public function handle(KindRuleService $rules): int
    {
        $category = Category::query()->where('name', $this->argument('category'))->first();
        if ($category === null) {
            $this->error("No existe la categoría '{$this->argument('category')}'.");

            return self::FAILURE;
        }
        $concept = $this->option('concept') ?: null;
        $target = $concept === null ? "categoría '{$category->name}'" : "'{$category->name}' › '{$concept}'";

        if ($this->argument('kind') === 'clear') {
            $this->info($rules->clear($category, $concept) ? "Marca quitada de {$target}." : "{$target} no tenía marca.");

            return self::SUCCESS;
        }

        $kind = ExpenseKind::tryFrom((string) $this->argument('kind'));
        if ($kind === null) {
            $this->error('kind debe ser committed, essential, occasional, discretionary, excluded o clear.');

            return self::FAILURE;
        }

        $rules->set($category, $kind, $concept);
        $this->info("{$target} → {$kind->value}");

        return self::SUCCESS;
    }
}
