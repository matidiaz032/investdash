<?php

namespace App\Console\Commands;

use App\Models\CardStatement;
use App\Services\Statements\StatementLineMatcher;
use App\Services\Statements\StatementPaymentMatcher;
use Illuminate\Console\Command;

class StatementsRematch extends Command
{
    protected $signature = 'statements:rematch';

    protected $description = 'Reintenta los enlaces de los resúmenes confirmados con el ledger (útil después de importar más datos de Budge).';

    public function handle(StatementPaymentMatcher $payments, StatementLineMatcher $lines): int
    {
        $linked = $changed = 0;
        foreach (CardStatement::query()->where('status', 'confirmed')->orderBy('due_on')->get() as $s) {
            $before = $s->payments()->pluck('status', 'currency')->all();
            $payments->match($s);
            $m = $lines->match($s);
            $linked += $m['purchases'] + $m['payments'];
            $changed += $before === $s->payments()->pluck('status', 'currency')->all() ? 0 : 1;
        }

        $this->info("Resúmenes con pagos que cambiaron de estado: {$changed} · consumos enlazados nuevos: {$linked}.");

        return self::SUCCESS;
    }
}
