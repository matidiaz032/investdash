<?php

namespace App\Console\Commands;

use App\Services\Fx\FxRateService;
use App\Services\Fx\FxUnavailableException;
use Illuminate\Console\Command;
use InvalidArgumentException;

class FxShow extends Command
{
    protected $signature = 'fx:show';

    protected $description = 'Muestra la cotización que se está usando y de dónde sale.';

    public function handle(FxRateService $fx): int
    {
        try {
            $q = $fx->current();
        } catch (FxUnavailableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("En uso: {$q->buy} (compra) / {$q->sell} (venta) · origen {$q->source} · {$q->date}");

        return self::SUCCESS;
    }
}
