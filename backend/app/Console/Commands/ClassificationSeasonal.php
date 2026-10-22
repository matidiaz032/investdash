<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Services\Classification\KindRuleService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ClassificationSeasonal extends Command
{
    protected $signature = 'classification:seasonal
        {category : Nombre de la categoría}
        {state : on | off}
        {--concept= : Concepto (si se omite, la regla de toda la categoría)}';

    protected $description = 'Marca un gasto FIJO como estacional (su monto depende de la época del año, como la luz).';

    public function handle(KindRuleService $rules): int
    {
        $category = Category::query()->where('name', $this->argument('category'))->first();
        if ($category === null || ! in_array($this->argument('state'), ['on', 'off'], true)) {
            $this->error($category === null ? "No existe la categoría '{$this->argument('category')}'." : 'state debe ser on u off.');

            return self::FAILURE;
        }

        try {
            $rules->setSeasonal($category, $this->option('concept') ?: null, $this->argument('state') === 'on');
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$category->name}" . ($this->option('concept') ? " › {$this->option('concept')}" : '') . ' → estacional: ' . $this->argument('state'));

        return self::SUCCESS;
    }
}
