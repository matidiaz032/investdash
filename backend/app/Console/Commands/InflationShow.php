<?php

namespace App\Console\Commands;

use App\Services\Inflation\InflationService;
use App\Support\InflationPresenter;
use Illuminate\Console\Command;

class InflationShow extends Command
{
    protected $signature = 'inflation:show {--as-of= : Mes en curso AAAA-MM (por defecto, el actual); se usan los meses completos anteriores}';

    protected $description = 'Muestra, por categoría, la tendencia propia, la tasa que fijaste y la que se usa.';

    public function handle(InflationService $inflation): int
    {
        $r = $inflation->rates($this->option('as-of') ?: null);
        $this->line("Último mes completo: {$r['last_month']} · ventana: {$inflation->window()} meses (reciente vs. anterior)");

        $fmt = fn (?float $p) => $p === null ? '—' : number_format($p, 2, ',', '.') . '%';
        $rows = array_map(fn ($c) => [
            $c->categoryName, $c->currency,
            $c->trend->status->value, $fmt(InflationPresenter::pct($c->trend->monthlyRate)),
            $c->overrideAnnual === null ? '' : $fmt(InflationPresenter::pct($c->overrideAnnual)) . ' anual',
            $c->source(), $fmt(InflationPresenter::pct($c->effectiveMonthly())), $fmt(InflationPresenter::pct($c->effectiveAnnual())),
        ], $r['rates']);

        $this->table(['Categoría', 'Mon.', 'Tendencia', 'Propia/mes', 'Fijada', 'Se usa', 'Usada/mes', 'Usada/año'], $rows);
        if ($rows === []) {
            $this->comment('No hay gasto en los meses completos de la ventana.');
        }

        return self::SUCCESS;
    }
}
