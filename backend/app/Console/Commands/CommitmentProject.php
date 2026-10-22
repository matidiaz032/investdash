<?php

namespace App\Console\Commands;

use App\Domain\Calendar\Month;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\Commitment;
use App\Services\Commitments\CommitmentProjector;
use Illuminate\Console\Command;

class CommitmentProject extends Command
{
    protected $signature = 'commitments:project {--from= : Mes inicial AAAA-MM (por defecto, el actual)} {--months=12}';

    protected $description = 'Proyecta cuánto pesan los compromisos mes a mes y cuándo se libera plata.';

    public function handle(CommitmentProjector $projector): int
    {
        $p = $projector->project(Commitment::query()->get(), $this->option('from') ?: Month::current(), (int) $this->option('months'));

        foreach ($p->months as $cur => $rows) {
            $this->line("== {$cur} ==");
            $this->table(['Mes', 'Cuotas', 'Total', 'Detalle'], array_map(fn ($r) => [
                $r['month'],
                $r['count'],
                (new Money($r['total_minor'], Currency::from($cur)))->toDecimalString(),
                implode(' · ', array_map(fn ($i) => "{$i['name']} {$i['number']}/{$i['of']}", $r['installments'])),
            ], $rows));

            foreach ($p->releases[$cur] ?? [] as $r) {
                $this->info("  ✓ {$r['name']} termina en {$r['last_installment_month']}: desde {$r['free_from_month']} liberás " . (new Money($r['freed_minor'], Currency::from($cur)))->toDecimalString() . " {$cur} por mes");
            }
        }
        if ($p->months === []) {
            $this->comment('No hay compromisos cargados. Alta: php artisan commitments:add ...');
        }

        return self::SUCCESS;
    }
}
