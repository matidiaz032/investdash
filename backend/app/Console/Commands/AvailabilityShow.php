<?php

namespace App\Console\Commands;

use App\Domain\Calendar\Month;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Services\Availability\AvailabilityService;
use App\Services\Fx\FxUnavailableException;
use Illuminate\Console\Command;

class AvailabilityShow extends Command
{
    protected $signature = 'availability:show {--month= : AAAA-MM (por defecto, el actual)} {--usd-ars= : Cotización puntual, sin guardarla} {--basis=average : previous (mes anterior) | average (promedio de 3 meses)}';

    protected $description = 'Muestra el libre del mes: ingreso − aporte − comprometido − tarjetas − esencial, con sus fuentes y opciones.';

    public function handle(AvailabilityService $service): int
    {
        try {
            $r = $service->forMonth($this->option('month') ?: Month::current(), $this->option('usd-ars') ?: null, null, $this->option('basis') === 'previous' ? 1 : 3);
        } catch (FxUnavailableException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $m = fn (int $minor) => number_format($minor / 100, 2, ',', '.');
        $a = $r['availability'];
        $inc = $r['income'];

        $this->line("== Libre de {$r['month']} (ARS) · base: " . ($r['basis'] === 1 ? 'mes anterior' : 'promedio 3 meses') . ' (' . implode(', ', $r['history']['months_used']) . ') ==');
        $this->line(sprintf('Ingreso (%s, trabajado %s): %s', $inc['source'], $inc['work_month'], $m($a->income)));
        $this->line(sprintf('  − Aporte al fondo (%s%%): %s', $r['fund']['pct'] * 100, $m($a->fundContribution)));
        $this->line('  − Comprometido: ' . $m($a->committed));
        $this->line('  − Tarjetas: ' . $m($a->cards));
        $this->line('  − Esencial: ' . $m($a->essential));
        $this->info('  = LIBRE: ' . $m($a->available) . ($a->deficit ? '  (DÉFICIT)' : ''));
        $this->line('Ocasional ' . $m($a->occasional) . ' · Gustos ' . $m($a->discretionary) . ' (referencia) → si los gastás como siempre queda ' . $m($a->leftNormal));
        $this->line(sprintf('Fondo: %s de %s (falta %s)', $m($r['fund']['current_minor']), $m($r['fund']['target_minor']), $m($a->fundGap)));
        $this->line("Cotización: {$r['fx']->buy} ({$r['fx']->source}, {$r['fx']->date})");

        foreach ($a->options as $o) {
            $this->line("  · {$o['label']}: al fondo +" . $m($o['extra_to_fund']) . ' · libre ' . $m($o['free']));
        }
        foreach ($r['alerts'] as $al) {
            $this->error('ALERTA: ' . $al['message']);
        }
        foreach ($r['warnings'] as $w) {
            $this->warn($w);
        }

        return self::SUCCESS;
    }
}
