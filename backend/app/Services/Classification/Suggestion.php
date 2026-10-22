<?php

namespace App\Services\Classification;

use App\Domain\Classification\ExpenseKind;

/** Sugerencia NO vinculante. `kind` null = no hay evidencia suficiente para opinar. */
final readonly class Suggestion
{
    public function __construct(
        public ?ExpenseKind $kind,
        public string $reason,
    ) {
    }
}
