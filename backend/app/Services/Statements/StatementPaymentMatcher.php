<?php

namespace App\Services\Statements;

use App\Models\Account;
use App\Models\CardStatement;
use App\Models\CardStatementPayment;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Enlaza cada resumen con el PAGO que lo cubrió en el ledger de Budge (gasto de categoría "Cards" en la cuenta
 * donde se paga esa tarjeta, cerca de la fecha de vencimiento).
 *
 * Estados por moneda:
 *  matched   hay un pago por el monto exacto
 *  mismatch  hay un pago de esa tarjeta pero por otro monto (queda la diferencia para revisar)
 *  missing   venció, ya hay ledger posterior y no se encontró ningún pago
 *  pending   todavía no hay ledger hasta esa fecha: no se puede saber
 *  no_data   el vencimiento es anterior al primer dato del ledger (Budge arranca en abril de 2026)
 *
 * Un mismo pago nunca cubre dos resúmenes (transaction_id es único).
 */
final class StatementPaymentMatcher
{
    /** @return list<CardStatementPayment> */
    public function match(CardStatement $statement): array
    {
        $cfg = config('investdash.statements');
        $issuer = $statement->issuer->value;
        $hint = $cfg['payment_hints'][$issuer] ?? null;
        $window = (int) $cfg['payment_window_days'];
        $latestLedger = Transaction::query()->max('occurred_on');
        $earliestLedger = Transaction::query()->min('occurred_on');

        $out = [];
        DB::transaction(function () use ($statement, $cfg, $issuer, $hint, $window, $latestLedger, $earliestLedger, &$out) {
            foreach ($statement->amountsDue() as $currency => $expected) {
                $accountName = $cfg['payment_accounts'][$issuer][$currency] ?? null;
                $accountId = $accountName === null ? null : Account::query()->where('name', $accountName)->value('id');

                $candidates = $accountId === null ? collect() : Transaction::query()
                    ->where('kind', 'expense')
                    ->where('currency', $currency)
                    ->where('account_id', $accountId)
                    ->whereHas('category', fn ($q) => $q->where('name', $cfg['payment_category']))
                    ->whereBetween('occurred_on', [
                        $statement->due_on->copy()->subDays($window)->toDateString(),
                        $statement->due_on->copy()->addDays($window)->toDateString(),
                    ])
                    // No tomar un pago que ya cubre OTRO resumen.
                    ->whereNotIn('id', CardStatementPayment::query()->whereNotNull('transaction_id')
                        ->where('card_statement_id', '!=', $statement->id)->select('transaction_id'))
                    ->get();

                $byHint = $hint === null ? $candidates : $candidates->filter(fn ($t) => str_contains(mb_strtolower($t->description), $hint));
                $closest = fn ($set) => $set->sortBy(fn ($t) => abs($t->occurred_on->diffInDays($statement->due_on)))->first();

                $exact = $candidates->where('amount_minor', $expected);
                $found = $closest($exact->filter(fn ($t) => $byHint->contains('id', $t->id))) ?? $closest($exact);

                [$status, $tx, $diff] = match (true) {
                    $found !== null => ['matched', $found, 0],
                    $byHint->isNotEmpty() => $this->nearest($byHint, $expected),
                    $latestLedger === null || $statement->due_on->toDateString() > $latestLedger => ['pending', null, null],
                    // Vencimiento anterior al primer dato de Budge: no se puede decir que "falta", simplemente no hay ledger.
                    $statement->due_on->copy()->addDays($window)->toDateString() < $earliestLedger => ['no_data', null, null],
                    default => ['missing', null, null],
                };

                $out[] = CardStatementPayment::query()->updateOrCreate(
                    ['card_statement_id' => $statement->id, 'currency' => $currency],
                    ['expected_minor' => $expected, 'transaction_id' => $tx?->id, 'difference_minor' => $diff, 'status' => $status],
                );
            }
        });

        return $out;
    }

    /** El pago de esa tarjeta que más se acerca al monto esperado: se informa como "mismatch" con su diferencia. */
    private function nearest($candidates, int $expected): array
    {
        $tx = $candidates->sortBy(fn ($t) => abs($t->amount_minor - $expected))->first();

        return ['mismatch', $tx, $tx->amount_minor - $expected];
    }
}
