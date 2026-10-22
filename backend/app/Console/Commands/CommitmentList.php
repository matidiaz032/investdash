<?php

namespace App\Console\Commands;

use App\Domain\Calendar\Month;
use App\Domain\Money\Money;
use App\Models\Commitment;
use Illuminate\Console\Command;

class CommitmentList extends Command
{
    protected $signature = 'commitments:list {--as-of= : Mes de referencia AAAA-MM (por defecto, el actual)} {--all : Incluye los ya terminados}';

    protected $description = 'Lista los compromisos con cuotas pagadas/restantes, mes de fin y cuánta plata libera cada uno.';

    public function handle(): int
    {
        $asOf = $this->option('as-of') ?: Month::current();
        Month::assertValid($asOf, 'Mes de referencia');

        $rows = [];
        $remaining = [];
        foreach (Commitment::query()->get()->sortBy(fn ($c) => $c->plan()->endMonth() . $c->name) as $c) {
            $plan = $c->plan();
            $state = $plan->stateAsOf($asOf);
            if ($state === 'finished' && ! $this->option('all')) {
                continue;
            }
            $cur = $plan->installment->currency->value;
            $left = $plan->remainingTotalAsOf($asOf);
            $remaining[$cur] = ($remaining[$cur] ?? 0) + $left->minor;

            $rows[] = [
                $c->name,
                $plan->installment->toDecimalString() . " {$cur}",
                $plan->paidAsOf($asOf) . '/' . $plan->lastNumber(),
                $plan->remainingAsOf($asOf),
                $left->toDecimalString(),
                $plan->endMonth(),
                'desde ' . $plan->freeFromMonth() . ': +' . $plan->installment->toDecimalString(),
                $state,
            ];
        }

        $this->line("Referencia: {$asOf} (la cuota que vence ese mes cuenta como pendiente)");
        $this->table(['Compromiso', 'Cuota', 'Pagadas', 'Faltan', 'Falta pagar', 'Termina', 'Libera', 'Estado'], $rows);
        foreach ($remaining as $cur => $minor) {
            $this->info("Total que falta pagar en {$cur}: " . (new Money($minor, \App\Domain\Money\Currency::from($cur)))->toDecimalString());
        }

        return self::SUCCESS;
    }
}
