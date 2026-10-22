<?php

namespace App\Console\Commands;

use App\Services\Income\IncomeCollectionService;
use Illuminate\Console\Command;

class IncomeSyncCollections extends Command
{
    protected $signature = 'income:sync-collections';

    protected $description = 'Crea/actualiza los cobros de Kunn a partir de los ingresos importados. No pisa lo cargado a mano. Idempotente.';

    public function handle(IncomeCollectionService $service): int
    {
        $n = $service->syncFromTransactions();
        $this->info($n === 0 ? 'Cobros al día: sin cambios.' : "Cobros creados o actualizados: {$n}.");

        return self::SUCCESS;
    }
}
