<?php

namespace App\Services\Statements;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\Statements\StatementLineKind;
use App\Models\CardStatementLine;
use App\Models\Transaction;

/**
 * Contrasta los pagos que el BANCO dice haber recibido (renglones "SU PAGO" de los resúmenes) con lo que está
 * registrado en el ledger de Budge. Lo que el banco recibió y no figura en Budge es plata que salió y no se anotó.
 *
 * Solo se mira desde el primer dato del ledger: antes de eso no se puede decir que "falta" (no hay datos).
 * Los residuos chicos (menos de $1 o US$1, típicos de redondeo y conversión) se marcan como `negligible`.
 */
final class PaymentReconciliation
{
    /** @return list<array<string, mixed>> */
    public function bankPayments(): array
    {
        $since = Transaction::query()->min('occurred_on');
        if ($since === null) {
            return [];
        }

        return CardStatementLine::query()
            ->with(['statement', 'matchedTransaction.account'])
            ->where('kind', StatementLineKind::Payment->value)
            ->where('amount_minor', '<', 0)
            ->where('occurred_on', '>=', $since)
            ->whereHas('statement', fn ($q) => $q->where('status', 'confirmed'))
            ->orderBy('occurred_on')
            ->get()
            ->map(function (CardStatementLine $l) {
                $amount = new Money(abs($l->amount_minor), Currency::from(trim($l->currency)));

                return [
                    'issuer' => $l->statement->issuer->value,
                    'statement_id' => $l->statement->id,
                    'paid_on' => $l->occurred_on->toDateString(),
                    'amount' => $amount,
                    'in_ledger' => $l->matchedTransaction !== null,
                    'transaction' => $l->matchedTransaction,
                    'negligible' => abs($l->amount_minor) < 100,
                ];
            })
            ->all();
    }

    /** @return list<array<string, mixed>> solo los pagos del banco que NO están en el ledger y no son residuos */
    public function gaps(): array
    {
        return array_values(array_filter($this->bankPayments(), fn ($p) => ! $p['in_ledger'] && ! $p['negligible']));
    }
}
