<?php

namespace App\Console\Commands;

use App\Domain\Money\Currency;
use App\Models\Category;
use App\Services\Inflation\InflationOverrideService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class InflationSet extends Command
{
    protected $signature = 'inflation:set
        {category : Nombre de la categoría}
        {annual : Tasa anual en % (ej. 30), o "clear" para volver a la tendencia propia}
        {--currency=ARS : ARS | USD | USDT}
        {--note= : Motivo, para acordarte después}';

    protected $description = 'Fija a mano la inflación anual de una categoría (pisa la tendencia propia) o la quita con "clear".';

    public function handle(InflationOverrideService $overrides): int
    {
        $category = Category::query()->where('name', $this->argument('category'))->first();
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency')));
        if ($category === null || $currency === null) {
            $this->error($category === null ? "No existe la categoría '{$this->argument('category')}'." : 'Moneda inválida.');

            return self::FAILURE;
        }

        if ($this->argument('annual') === 'clear') {
            $this->info($overrides->clear($category, $currency) ? 'Tasa quitada: vuelve la tendencia propia.' : 'No había tasa fijada.');

            return self::SUCCESS;
        }
        if (! is_numeric($this->argument('annual'))) {
            $this->error('La tasa anual debe ser un número (ej. 30) o "clear".');

            return self::FAILURE;
        }

        try {
            $o = $overrides->set($category, $currency, (float) $this->argument('annual'), $this->option('note') ?: null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$category->name} ({$currency->value}) → " . (float) $o->annual_percent . '% anual');

        return self::SUCCESS;
    }
}
