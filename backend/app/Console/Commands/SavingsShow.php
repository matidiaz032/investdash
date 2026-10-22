<?php

namespace App\Console\Commands;

use App\Services\Savings\SavingsService;
use Illuminate\Console\Command;

class SavingsShow extends Command
{
    protected $signature = 'savings:show';

    protected $description = 'Muestra el balde de ahorro de mayor riesgo: aportado, valor actual y resultado.';

    public function handle(SavingsService $savings): int
    {
        $s = $savings->summary();
        $m = fn (?int $minor) => $minor === null ? '—' : number_format($minor / 100, 2, ',', '.');

        $this->line('Aportado: ' . $m($s->contributed) . ' · Retirado: ' . $m($s->withdrawn));
        $this->line('Valor actual: ' . $m($s->currentValue) . ($s->valuationDate ? " (tasado el {$s->valuationDate})" : ' (sin tasación)'));
        $this->line('Resultado: ' . $m($s->gain) . ($s->gainPct === null ? '' : sprintf(' (%.2f%%)', $s->gainPct * 100)));
        $this->table(['ID', 'Tipo', 'Fecha', 'Monto', 'Nota'], array_map(
            fn ($e) => [$e->id, $e->entry_type->value, $e->occurred_on->format('Y-m-d'), $m($e->amount_minor), $e->note],
            $savings->entries(),
        ));

        return self::SUCCESS;
    }
}
