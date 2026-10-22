<?php

namespace App\Console\Commands;

use App\Services\Fx\FxRateService;
use App\Services\Fx\FxUnavailableException;
use Illuminate\Console\Command;
use InvalidArgumentException;

class FxRefresh extends Command
{
    protected $signature = 'fx:refresh';

    protected $description = 'Trae el dólar oficial desde dolarapi.com y lo guarda (una vez por día).';

    public function handle(FxRateService $fx): int
    {
        try {
            $r = $fx->refreshOfficial();
        } catch (FxUnavailableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Oficial {$r->rate_date->format('Y-m-d')}: compra {$r->buy} · venta {$r->sell}");

        return self::SUCCESS;
    }
}
