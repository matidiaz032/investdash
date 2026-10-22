<?php

namespace App\Console\Commands;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\CardStatement;
use Illuminate\Console\Command;

class StatementsShow extends Command
{
    protected $signature = 'statements:show {id : ID del resumen (ver statements:list)}';

    protected $description = 'Muestra un resumen: controles de integridad, renglones y pago enlazado.';

    public function handle(): int
    {
        $s = CardStatement::query()->with(['lines.matchedTransaction', 'payments.transaction'])->find($this->argument('id'));
        if ($s === null) {
            $this->error('No existe ese resumen.');

            return self::FAILURE;
        }

        $this->info("{$s->issuer->label()} · cierre {$s->closing_on->format('d/m/Y')} · vence {$s->due_on->format('d/m/Y')} · {$s->status} · archivo {$s->source_name}");

        $this->line('Controles de integridad:');
        foreach ($s->checks as $c) {
            $cur = Currency::from(trim($c['currency']));
            $this->line(sprintf(
                '  %s %s  (esperado %s, dio %s)',
                $c['ok'] ? '✓' : '✗', $c['name'],
                (new Money($c['expected_minor'], $cur))->toDecimalString(), (new Money($c['actual_minor'], $cur))->toDecimalString(),
            ));
        }
        foreach ($s->warnings ?? [] as $w) {
            $this->warn("  ! {$w}");
        }

        $this->table(['Fecha', 'Tipo', 'Detalle', 'Moneda', 'Monto', 'Cuota', 'En el ledger'], $s->lines->map(fn ($l) => [
            $l->occurred_on?->format('d/m/y') ?? '—', $l->kind->value, $l->description, trim($l->currency),
            (new Money((int) $l->amount_minor, Currency::from(trim($l->currency))))->toDecimalString(),
            $l->installment_total ? "{$l->installment_number}/{$l->installment_total}" : '',
            $l->matchedTransaction ? '#' . $l->matchedTransaction->id : '',
        ])->all());

        foreach ($s->payments as $p) {
            $cur = Currency::from(trim($p->currency));
            $this->line(sprintf(
                'Pago %s: esperado %s → %s%s',
                trim($p->currency), (new Money((int) $p->expected_minor, $cur))->toDecimalString(), $p->status,
                $p->transaction ? " (ledger #{$p->transaction->id}, {$p->transaction->occurred_on->format('d/m/Y')}, “{$p->transaction->description}”)" : '',
            ));
        }

        return self::SUCCESS;
    }
}
