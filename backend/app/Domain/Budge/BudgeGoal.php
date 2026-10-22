<?php

namespace App\Domain\Budge;

use App\Domain\Money\Money;

/** Una meta de Budge. El monto requerido y el acumulado pueden estar en monedas distintas. */
final readonly class BudgeGoal
{
    public function __construct(
        public string $name,
        public Money $required,
        public Money $accumulated,
        public ?string $plannedOn,       // Y-m-d
        public ?string $category,
        public ?string $description,
    ) {
    }
}
