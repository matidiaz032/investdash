<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Services\Reports\SpendingReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SpendingReportController extends Controller
{
    public function show(Request $request, SpendingReport $report): JsonResponse
    {
        $validated = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $r = $report->forMonth($validated['month']);

        $money = fn (int $minor, string $cur) => ['amount' => (new Money($minor, Currency::from($cur)))->toDecimalString(), 'currency' => $cur];

        return response()->json(['data' => [
            'month' => $r->month,
            'expenses_by_kind' => collect($r->expenseByKind)->map(
                fn ($kinds, $cur) => collect($kinds)->map(fn ($m) => $money($m, $cur))
            ),
            'budget_expense' => collect(array_keys($r->expenseByKind))->mapWithKeys(fn ($cur) => [$cur => $money($r->budgetExpense($cur), $cur)]),
            'income' => collect($r->income)->map(fn ($m, $cur) => $money($m, $cur)),
            'by_wallet_role' => collect($r->byWalletRole)->map(
                fn ($roles, $cur) => collect($roles)->map(fn ($kinds) => collect($kinds)->map(fn ($m) => $money($m, $cur)))
            ),
            // Pagos de tarjeta con resumen confirmado: del pago solo cuenta lo que no está contado como consumo.
            'card_payments_adjusted' => collect($r->cardPaymentsAdjusted)->map(fn ($c) => [
                'description' => $c['description'], 'statement_id' => $c['statement_id'],
                'paid' => $money($c['paid_minor'], $c['currency']),
                'already_counted_as_purchases' => $money($c['explained_minor'], $c['currency']),
                'counted' => $money($c['counted_minor'], $c['currency']),
            ])->values(),
            // Pagos "Cards" sin resumen: cuentan enteros, así que pueden duplicar consumos ya cargados.
            'card_payments_without_statement' => collect($r->cardPaymentsUnlinked)->map(fn ($c, $cur) => [
                'count' => $c['count'], 'total' => $money($c['total_minor'], $cur),
            ]),
            // Gasto del mes por categoría (sin lo excluido), de mayor a menor, con su reparto fijo/variable/sin clasificar.
            'by_category' => collect($r->byCategory)->map(fn ($cats, $cur) => collect($cats)->sortByDesc('total_minor')->map(fn ($c) => [
                'category_id' => $c['category_id'],
                'category' => $c['category'],
                'total' => $money($c['total_minor'], $cur),
                'count' => $c['count'],
                'kinds' => collect($c['kinds'])->map(fn ($m) => $money($m, $cur)),
            ])->values()),
            'unclassified_top' => collect($r->unclassified)->map(fn ($u) => [
                'category' => $u['category'],
                'concept' => $u['concept'],
                'count' => $u['count'],
                'total' => $money($u['total_minor'], $u['currency']),
            ])->values(),
        ]]);
    }
}
