<?php

namespace App\Services\Statements;

use App\Domain\Statements\ParsedStatement;
use App\Models\CardStatement;

final readonly class StatementImportResult
{
    /**
     * @param  'created'|'duplicate'|'conflict'  $action
     *  created    resumen nuevo, queda propuesto (hay que confirmarlo)
     *  duplicate  ya estaba (mismo emisor y cierre, mismos saldos), aunque el archivo se llame distinto
     *  conflict   mismo emisor y cierre pero con saldos DISTINTOS: no se pisa nada
     */
    public function __construct(
        public string $action,
        public CardStatement $statement,
        public ParsedStatement $parsed,
        public string $message,
    ) {
    }
}
