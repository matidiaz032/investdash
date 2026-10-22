<?php

namespace App\Services\Statements;

use App\Domain\Statements\StatementLineKind;
use App\Models\Account;
use App\Models\CardStatement;
use App\Models\CardStatementLine;
use App\Models\Transaction;

/**
 * Enlaza renglones del resumen con filas del ledger de Budge. Dos clases de enlace:
 *
 *  1. CONSUMOS: un consumo del resumen que YA está cargado como gasto individual en la cuenta de la tarjeta.
 *     Es el origen del doble conteo: Budge guarda "Mercado Libre $66.713,21" en la cuenta Visa crédito y, además,
 *     ese monto va dentro del pago de la tarjeta (categoría "Cards").
 *
 *  2. PAGOS: cada "SU PAGO" que el banco informa haber recibido contra el gasto "Cards" del ledger. Esto es más
 *     fiel que comparar "una deuda = un pago": hay pagos partidos (el resumen de junio de MasterCard muestra
 *     $16.105,57 y $38.588,88 que suman la deuda de $54.694,45) y el banco manda sobre qué se pagó y cuándo.
 *     Un pago del banco sin gemelo en el ledger es plata que salió y no está registrada en Budge.
 *
 * Un gasto del ledger solo puede enlazarse una vez.
 */
final class StatementLineMatcher
{
    /** @return array{purchases: int, payments: int} cantidad de enlaces NUEVOS en esta corrida */
    public function match(CardStatement $statement): array
    {
        return ['purchases' => $this->matchPurchases($statement), 'payments' => $this->matchPayments($statement)];
    }

    private function matchPurchases(CardStatement $statement): int
    {
        $cardAccount = config("investdash.statements.card_accounts.{$statement->issuer->value}");
        $accountId = $cardAccount === null ? null : Account::query()->where('name', $cardAccount)->value('id');
        if ($accountId === null) {
            return 0;
        }
        $window = (int) config('investdash.statements.line_window_days');

        $linked = 0;
        $lines = $statement->lines()
            ->whereIn('kind', [StatementLineKind::Purchase->value, StatementLineKind::Installment->value])
            ->whereNull('matched_transaction_id')
            ->where('amount_minor', '>', 0)
            ->whereNotNull('occurred_on')
            ->get();

        foreach ($lines as $line) {
            $tx = $this->closest(
                Transaction::query()
                    ->where('account_id', $accountId)
                    ->where('currency', trim($line->currency))
                    ->where('amount_minor', $line->amount_minor),
                $line,
                $window,
            );
            if ($tx !== null) {
                $line->update(['matched_transaction_id' => $tx->id]);
                $linked++;
            }
        }

        return $linked;
    }

    private function matchPayments(CardStatement $statement): int
    {
        $cfg = config('investdash.statements');
        $issuer = $statement->issuer->value;
        $hint = $cfg['payment_hints'][$issuer] ?? null;
        $window = (int) $cfg['payment_window_days'];

        $linked = 0;
        $lines = $statement->lines()
            ->where('kind', StatementLineKind::Payment->value)
            ->whereNull('matched_transaction_id')
            ->where('amount_minor', '<', 0)
            ->whereNotNull('occurred_on')
            ->get();

        foreach ($lines as $line) {
            $currency = trim($line->currency);
            $accountName = $cfg['payment_accounts'][$issuer][$currency] ?? null;
            $accountId = $accountName === null ? null : Account::query()->where('name', $accountName)->value('id');
            if ($accountId === null) {
                continue;
            }

            $base = Transaction::query()
                ->where('account_id', $accountId)
                ->where('currency', $currency)
                ->where('amount_minor', abs($line->amount_minor))
                ->whereHas('category', fn ($q) => $q->where('name', $cfg['payment_category']));

            // Con la pista de la tarjeta en la descripción ("Visa ARS") se evita confundir dos pagos del mismo monto.
            $tx = ($hint !== null ? $this->closest((clone $base)->where('description', 'like', "%{$hint}%"), $line, $window) : null)
                ?? $this->closest($base, $line, $window);

            if ($tx !== null) {
                $line->update(['matched_transaction_id' => $tx->id]);
                $linked++;
            }
        }

        return $linked;
    }

    /** La fila del ledger más cercana en fecha, dentro de la ventana y que no esté ya enlazada a otro renglón. */
    private function closest($query, CardStatementLine $line, int $window): ?Transaction
    {
        return $query
            ->where('kind', 'expense')
            ->whereBetween('occurred_on', [$line->occurred_on->copy()->subDays($window)->toDateString(), $line->occurred_on->copy()->addDays($window)->toDateString()])
            ->whereNotIn('id', CardStatementLine::query()->whereNotNull('matched_transaction_id')->select('matched_transaction_id'))
            ->get()
            ->sortBy(fn ($t) => abs($t->occurred_on->diffInDays($line->occurred_on)))
            ->first();
    }
}
