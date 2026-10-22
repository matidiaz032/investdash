<?php

namespace App\Services\Reports;

use App\Models\CardStatementPayment;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto de un pago de tarjeta ("Cards" en Budge) ya está contado como gasto por separado.
 *
 * Sin resumen, el pago agregado y los consumos de la cuenta de tarjeta se suman los dos: doble conteo.
 * Con el resumen confirmado sabemos qué consumos de ese pago ya están en el ledger (las líneas
 * enlazadas), así que del pago solo cuenta el RESTO: cuotas de compras viejas, intereses, comisiones...
 * lo que nadie había cargado como gasto individual.
 */
final class CardPaymentCoverage
{
    /**
     * @param  list<int>  $transactionIds  pagos "Cards" del ledger
     * @return array<int, array{paid_minor: int, explained_minor: int, counted_minor: int, statement_id: int}>  solo los pagos vinculados a un resumen
     */
    public function forPayments(array $transactionIds): array
    {
        if ($transactionIds === []) {
            return [];
        }

        $out = [];
        $payments = CardStatementPayment::query()->whereIn('transaction_id', $transactionIds)->with('transaction:id,amount_minor')->get();
        foreach ($payments as $p) {
            // Consumos de ESE resumen, en la moneda del pago, que ya figuran como gasto en el ledger.
            $explained = (int) DB::table('card_statement_lines as l')
                ->join('transactions as t', 't.id', '=', 'l.matched_transaction_id')
                ->where('l.card_statement_id', $p->card_statement_id)
                ->where('l.currency', $p->currency)
                ->where('l.kind', 'purchase')
                ->sum('t.amount_minor');

            $paid = (int) $p->transaction->amount_minor;
            $out[$p->transaction_id] = [
                'paid_minor' => $paid,
                'explained_minor' => min($explained, $paid),     // nunca más de lo pagado
                'counted_minor' => max(0, $paid - $explained),
                'statement_id' => $p->card_statement_id,
            ];
        }

        return $out;
    }
}
