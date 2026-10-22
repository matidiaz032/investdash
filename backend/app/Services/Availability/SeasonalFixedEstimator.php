<?php

namespace App\Services\Availability;

use App\Domain\Calendar\Month;
use App\Domain\Classification\ExpenseKind;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\KindRule;
use App\Models\Transaction;
use App\Services\Fx\FxQuote;
use App\Services\Fx\FxRateService;

/**
 * Gastos fijos ESTACIONALES (la luz: se paga todos los meses, pero en verano sale más que en invierno).
 *
 * Para un concepto marcado como estacional, el promedio de los últimos 3 meses miente según la época. Estimación:
 *   1. el MISMO MES del año anterior, si hay datos (captura la estación de verdad);
 *   2. si todavía no hay un año de historia, el MÁXIMO de los últimos 12 meses (conservador: mejor sobrar que faltar).
 * Se usa la regla que aplica a cada gasto (la del concepto pisa a la de la categoría), igual que KindResolver.
 */
final class SeasonalFixedEstimator
{
    public function __construct(private readonly FxRateService $fx)
    {
    }

    /** @return array<int, array<string, KindRule>>  category_id => [concept_key => regla], solo categorías con alguna regla estacional */
    private function rules(): array
    {
        $categories = KindRule::query()->where('seasonal', true)->where('kind', ExpenseKind::Committed->value)->pluck('category_id')->unique();
        $out = [];
        foreach (KindRule::query()->whereIn('category_id', $categories)->get() as $r) {
            $out[$r->category_id][$r->concept_key] = $r;
        }

        return $out;
    }

    public function hasSeasonal(): bool
    {
        return KindRule::query()->where('seasonal', true)->where('kind', ExpenseKind::Committed->value)->exists();
    }

    /** Total del mes de los gastos fijos estacionales, en ARS (unidad menor). */
    public function monthTotal(string $month, FxQuote $quote): int
    {
        Month::assertValid($month);
        $rules = $this->rules();
        if ($rules === []) {
            return 0;
        }

        $total = 0;
        $txs = Transaction::query()->where('kind', TransactionKind::Expense->value)->whereIn('category_id', array_keys($rules))
            ->whereBetween('occurred_on', ["{$month}-01", date('Y-m-t', strtotime("{$month}-01"))])
            ->get(['category_id', 'concept_key', 'amount_minor', 'currency']);
        foreach ($txs as $t) {
            $rule = $rules[$t->category_id][$t->concept_key] ?? $rules[$t->category_id][''] ?? null;
            if ($rule?->seasonal && $rule->kind === ExpenseKind::Committed) {
                $total += $this->fx->toArs(new Money($t->amount_minor, Currency::from(trim($t->currency))), $quote)->minor;
            }
        }

        return $total;
    }

    /** @return array{estimate: int, basis: string}|null  null si no hay conceptos estacionales o no hay datos */
    public function estimate(string $month, FxQuote $quote): ?array
    {
        if (! $this->hasSeasonal()) {
            return null;
        }

        $lastYear = $this->monthTotal(Month::add($month, -12), $quote);
        if ($lastYear > 0) {
            return ['estimate' => $lastYear, 'basis' => 'last_year'];
        }

        $max = 0;
        for ($i = 1; $i <= 12; $i++) {
            $max = max($max, $this->monthTotal(Month::add($month, -$i), $quote));
        }

        return $max > 0 ? ['estimate' => $max, 'basis' => 'max_recent'] : null;
    }

    /** @return list<string>  "Categoría › concepto" de lo marcado como estacional */
    public function names(): array
    {
        return KindRule::query()->with('category:id,name')->where('seasonal', true)->where('kind', ExpenseKind::Committed->value)->get()
            ->map(fn ($r) => $r->category->name . ($r->concept_key === '' ? '' : ' › ' . $r->concept_key))->all();
    }
}
