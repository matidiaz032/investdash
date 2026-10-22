<?php

namespace App\Services\Reports;

/**
 * Resultado de un reporte mensual. Todos los montos son enteros en unidad menor y están
 * SEPARADOS por moneda: convertir a una sola moneda requiere una cotización y llega más adelante.
 */
final readonly class SpendingReportData
{
    /**
     * @param  array<string, array<string, int>>  $expenseByKind  moneda => [committed|essential|occasional|discretionary|excluded|unclassified => monto]
     * @param  array<string, int>  $income  moneda => monto
     * @param  array<string, array<string, array<string, int>>>  $byWalletRole  moneda => rol de billetera => tipo => monto
     * @param  list<array{category: string, concept: string, currency: string, total_minor: int, count: int}>  $unclassified  los más grandes sin clasificar
     * @param  list<array{description: string, currency: string, paid_minor: int, explained_minor: int, counted_minor: int, statement_id: int}>  $cardPaymentsAdjusted  pagos de tarjeta de los que solo cuenta el resto
     * @param  array<string, array<int, array{category_id: ?int, category: string, total_minor: int, count: int, kinds: array<string, int>}>>  $byCategory  moneda => categoría => total y reparto por tipo (sin lo excluido)
     * @param  array<string, array{count: int, total_minor: int}>  $cardPaymentsUnlinked  pagos "Cards" sin resumen: cuentan enteros (posible doble conteo)
     */
    public function __construct(
        public string $month,
        public array $expenseByKind,
        public array $income,
        public array $byWalletRole,
        public array $unclassified,
        public array $cardPaymentsAdjusted = [],
        public array $cardPaymentsUnlinked = [],
        public array $byCategory = [],
    ) {
    }

    /** Niveles que cuentan como consumo (todo menos lo excluido; lo sin clasificar también es gasto real). */
    public const SPENDING_LEVELS = ['committed', 'essential', 'occasional', 'discretionary', 'unclassified'];

    /** Gasto que cuenta para el presupuesto en una moneda: todo menos lo excluido (incluye lo sin clasificar). */
    public function budgetExpense(string $currency): int
    {
        $k = $this->expenseByKind[$currency] ?? [];

        return array_sum(array_intersect_key($k, array_flip(self::SPENDING_LEVELS)));
    }
}
