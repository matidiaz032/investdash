<?php

namespace App\Services\Statements;

use App\Models\CardStatement;
use RuntimeException;

/**
 * Confirmar un resumen es la acción explícita del usuario que lo convierte de propuesta en dato. Recién ahí:
 *  - se enlaza con el pago del ledger,
 *  - se enlazan sus consumos con los gastos ya cargados en la cuenta de la tarjeta,
 *  - y sus cuotas pasan a ser compromisos.
 * Un resumen con algún control de integridad en rojo no se confirma salvo que se fuerce a propósito.
 */
final class StatementConfirmationService
{
    public function __construct(
        private readonly StatementPaymentMatcher $payments,
        private readonly StatementLineMatcher $lines,
        private readonly CommitmentsFromStatements $commitments,
    ) {
    }

    /** @return array{payments: list<array<string, mixed>>, linked_lines: array{purchases: int, payments: int}, commitments: array<string, mixed>} */
    public function confirm(CardStatement $statement, bool $force = false): array
    {
        if (! $statement->checks_ok && ! $force) {
            throw new RuntimeException('El resumen tiene controles de integridad en rojo: revisalo o confirmalo con force a propósito.');
        }

        if (! $statement->isConfirmed()) {
            $statement->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        }

        // Idempotente: volver a confirmar solo reintenta los enlaces (por ejemplo, tras importar más ledger de Budge).
        $payments = $this->payments->match($statement);

        return [
            'payments' => array_map(fn ($p) => ['currency' => trim($p->currency), 'status' => $p->status, 'difference_minor' => $p->difference_minor], $payments),
            'linked_lines' => $this->lines->match($statement),
            'commitments' => $this->commitments->sync($statement),
        ];
    }
}
