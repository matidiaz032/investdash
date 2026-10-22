<?php

namespace App\Domain\Budge;

/**
 * Contenido completo de un CSV de Budge ya parseado.
 *
 * Deliberadamente NO guarda el "User ID" del encabezado: es un identificador
 * personal que no hace falta para nada.
 */
final readonly class BudgeExport
{
    /**
     * @param  list<BudgeRow>  $rows
     * @param  list<BudgeAccount>  $accounts
     * @param  list<BudgeGoal>  $goals
     */
    public function __construct(
        public string $periodFrom,       // Y-m-d
        public string $periodTo,         // Y-m-d
        public array $rows,
        public array $accounts,
        public array $goals,
    ) {
    }
}
