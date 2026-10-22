<?php

namespace App\Domain\Classification;

use App\Domain\Ledger\TransactionFingerprint;

/**
 * Clave normalizada del "concepto" de un gasto (su descripción): "Verdulería " y "verduleria" son
 * el mismo concepto. Es lo que permite clasificar "Luz" y "Internet" distinto aunque ambos sean
 * de la categoría Services.
 */
final class ConceptKey
{
    public const MAX_LENGTH = 120;

    public static function from(string $description): string
    {
        return mb_substr(TransactionFingerprint::normalize($description), 0, self::MAX_LENGTH);
    }
}
