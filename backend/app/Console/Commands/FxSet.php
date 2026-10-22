<?php

namespace App\Console\Commands;

use App\Services\Fx\FxRateService;
use App\Services\Fx\FxUnavailableException;
use Illuminate\Console\Command;
use InvalidArgumentException;

class FxSet extends Command
{
    protected $signature = 'fx:set {rate : ARS por USD (ej. 1380.5)}';

    protected $description = 'Carga a mano la cotización (por ejemplo la que te paga Prex). Si es más reciente o igual que la oficial, se usa esta.';

    public function handle(FxRateService $fx): int
    {
        try {
            $r = $fx->setManual((string) $this->argument('rate'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Manual {$r->rate_date->format('Y-m-d')}: {$r->buy}");

        return self::SUCCESS;
    }
}
