<?php

namespace App\Services\Commitments;

/**
 * Resultado de proyectar los compromisos. Todo SEPARADO POR MONEDA: no hay conversión acá.
 *
 * @phpstan-type Month array{month: string, total_minor: int, count: int, installments: list<array{id: int, name: string, number: int, of: int, amount_minor: int}>}
 */
final readonly class CommitmentProjection
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $months  moneda => meses del horizonte, en orden
     * @param  array<string, list<array<string, mixed>>>  $releases  moneda => compromisos que terminan dentro del horizonte
     */
    public function __construct(
        public string $from,
        public int $horizon,
        public array $months,
        public array $releases,
    ) {
    }
}
