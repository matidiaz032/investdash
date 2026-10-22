<?php

namespace App\Services\Reports;

use App\Domain\Ledger\TransactionKind;
use App\Models\Transaction;
use App\Services\Classification\KindResolver;
use InvalidArgumentException;

/**
 * Reporte mensual: cuánto se gastó por tipo (fijo / variable / excluido / sin clasificar), por
 * moneda, y desde qué rol de billetera salió cada tipo (por ejemplo: gasto variable pagado desde
 * la cuenta de fijos).
 *
 * Lo "sin clasificar" se muestra SIEMPRE aparte y no se reparte en ningún otro balde: la app no
 * decide por el usuario, solo le muestra cuánto falta decidir.
 */
final class SpendingReport
{
    public function __construct(private readonly KindResolver $resolver, private readonly CardPaymentCoverage $cards)
    {
    }

    public function forMonth(string $month): SpendingReportData
    {
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException("Mes inválido '{$month}' (se espera AAAA-MM).");
        }
        $start = "{$month}-01";
        $end = date('Y-m-t', strtotime($start));

        $byKind = [];
        $income = [];
        $byRole = [];
        $unclassified = [];

        $transactions = Transaction::query()
            ->with(['account:id,name,role', 'category:id,name'])
            ->whereBetween('occurred_on', [$start, $end])
            ->get();

        // Pagos de tarjeta: si hay resumen confirmado, solo cuenta lo que no está contado en los consumos individuales.
        $paymentCategory = config('investdash.statements.payment_category');
        $cardPayments = $transactions
            ->filter(fn ($t) => $t->kind === TransactionKind::Expense && $t->category?->name === $paymentCategory)
            ->pluck('id')->all();
        $coverage = $this->cards->forPayments($cardPayments);
        $cardAdjusted = [];
        $cardUnlinked = [];
        $byCategory = [];

        foreach ($transactions as $t) {
            $cur = trim($t->currency);
            $amount = $t->amount_minor;

            if ($t->kind === TransactionKind::Income) {
                $income[$cur] = ($income[$cur] ?? 0) + $t->amount_minor;

                continue;
            }

            if (in_array($t->id, $cardPayments, true)) {
                if (isset($coverage[$t->id])) {
                    $c = $coverage[$t->id];
                    $amount = $c['counted_minor'];
                    $cardAdjusted[] = ['description' => $t->description, 'currency' => $cur, 'paid_minor' => $c['paid_minor'], 'explained_minor' => $c['explained_minor'], 'counted_minor' => $amount, 'statement_id' => $c['statement_id']];
                } else {
                    $cardUnlinked[$cur] = ['count' => ($cardUnlinked[$cur]['count'] ?? 0) + 1, 'total_minor' => ($cardUnlinked[$cur]['total_minor'] ?? 0) + $t->amount_minor];
                }
            }

            $kind = $this->resolver->resolve($t->category_id, $t->concept_key)?->value ?? 'unclassified';
            $role = $t->account->role?->value ?? 'unassigned';

            if ($kind !== 'excluded') {
                // Desglose por categoría (lo excluido no es consumo y no se muestra como gasto).
                $c = &$byCategory[$cur][$t->category_id ?? 0];
                $c ??= ['category_id' => $t->category_id, 'category' => $t->category?->name ?? '(sin categoría)', 'total_minor' => 0, 'count' => 0, 'kinds' => []];
                $c['total_minor'] += $amount;
                $c['count']++;
                $c['kinds'][$kind] = ($c['kinds'][$kind] ?? 0) + $amount;
                unset($c);
            }

            $byKind[$cur][$kind] = ($byKind[$cur][$kind] ?? 0) + $amount;
            $byRole[$cur][$role][$kind] = ($byRole[$cur][$role][$kind] ?? 0) + $amount;

            if ($kind === 'unclassified') {
                $key = ($t->category_id ?? 0) . '|' . $t->concept_key . '|' . $cur;
                $unclassified[$key] ??= [
                    'category' => $t->category?->name ?? '(sin categoría)',
                    'concept' => $t->description,
                    'currency' => $cur,
                    'total_minor' => 0,
                    'count' => 0,
                ];
                $unclassified[$key]['total_minor'] += $amount;
                $unclassified[$key]['count']++;
            }
        }

        usort($unclassified, fn ($a, $b) => $b['total_minor'] <=> $a['total_minor']);

        return new SpendingReportData($month, $byKind, $income, $byRole, array_slice($unclassified, 0, 10), $cardAdjusted, $cardUnlinked, $byCategory);
    }
}
