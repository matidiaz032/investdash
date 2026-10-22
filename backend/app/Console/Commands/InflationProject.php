<?php

namespace App\Console\Commands;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Services\Inflation\SpendingProjection;
use Illuminate\Console\Command;
use InvalidArgumentException;

class InflationProject extends Command
{
    protected $signature = 'inflation:project {--as-of= : Mes en curso AAAA-MM} {--months=12 : Horizonte (1 a 24)}';

    protected $description = 'Proyecta el gasto por categoría con su inflación (a 6 y 12 meses) y muestra cuánto suma la inflación.';

    public function handle(SpendingProjection $projection): int
    {
        try {
            $p = $projection->project($this->option('as-of') ?: null, (int) $this->option('months'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line("Base: meses completos hasta {$p['last_month']} · se proyecta desde {$p['first_month']}");

        foreach ($p['currencies'] as $cur => $c) {
            $money = fn (int $minor) => (new Money($minor, Currency::from($cur)))->toDecimalString();
            $this->line("== {$cur} ==");
            $this->table(['Categoría', 'Se usa', 'Anual', 'Base/mes', 'Mes 1', 'Último mes'], array_map(fn ($l) => [
                $l['rate']->categoryName, $l['rate']->source(), round($l['rate']->effectiveAnnual() * 100, 1) . '%',
                $money($l['base_minor']), $money($l['months_minor'][0]), $money(end($l['months_minor'])),
            ], $c['lines']));

            foreach ($c['totals'] as $t) {
                $this->info("  A {$t['months']} meses: {$money($t['projected_minor'])} (sin inflación {$money($t['flat_minor'])}; la inflación suma {$money($t['inflation_effect_minor'])})");
            }
        }
        if ($p['currencies'] === []) {
            $this->comment('No hay gasto en la ventana: nada que proyectar.');
        }

        return self::SUCCESS;
    }
}
