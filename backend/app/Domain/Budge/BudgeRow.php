<?php

namespace App\Domain\Budge;

use App\Domain\Money\Money;

/** Una fila de la sección de transacciones del CSV de Budge, tal cual viene (monto CON signo). */
final readonly class BudgeRow
{
    public function __construct(
        public int $line,                // línea aproximada en el archivo, para mensajes de error
        public string $date,             // Y-m-d
        public string $payment,          // en Budge es el "concepto"; para nosotros, la descripción
        public bool $paid,
        public Money $amount,            // negativo = gasto, positivo = ingreso
        public string $account,
        public string $category,
        public ?string $subcategory,
        public ?string $goal,
        public ?string $description,     // en Budge es la nota libre
    ) {
    }
}
