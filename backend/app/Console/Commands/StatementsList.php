<?php

namespace App\Console\Commands;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\CardStatement;
use Illuminate\Console\Command;

class StatementsList extends Command
{
    protected $signature = 'statements:list {--status= : proposed | confirmed} {--issuer= : naranja_x | visa | mastercard}';

    protected $description = 'Lista los resúmenes cargados con su estado, controles y el pago que los cubrió.';

    public function handle(): int
    {
        $rows = [];
        $query = CardStatement::query()->with('payments')->orderBy('due_on');
        if ($this->option('status')) {
            $query->where('status', $this->option('status'));
        }
        if ($this->option('issuer')) {
            $query->where('issuer', $this->option('issuer'));
        }

        foreach ($query->get() as $s) {
            $pay = $s->payments->map(fn ($p) => trim($p->currency) . ':' . $p->status)->implode(' ');
            $rows[] = [
                $s->id, $s->issuer->label(), $s->closing_on->format('d/m/Y'), $s->due_on->format('d/m/Y'),
                (new Money((int) $s->balance_ars_minor, Currency::ARS))->toDecimalString()
                    . ($s->balance_usd_minor ? ' + USD ' . (new Money((int) $s->balance_usd_minor, Currency::USD))->toDecimalString() : ''),
                $s->status, $s->checks_ok ? 'ok' : 'REVISAR', $pay ?: '—',
            ];
        }

        $this->table(['ID', 'Emisor', 'Cierre', 'Vence', 'Saldo', 'Estado', 'Controles', 'Pago (ledger)'], $rows);

        return self::SUCCESS;
    }
}
