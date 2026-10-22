<?php

namespace App\Domain\Ledger;

use Illuminate\Support\Str;

/**
 * Identidad estable de una transacción, para que reimportar no duplique.
 *
 * Qué entra: fecha, tipo, moneda, monto, cuenta y descripción (normalizadas).
 * Qué NO entra: categoría, nota y pendiente, porque son cosas que el usuario
 * puede cambiar después sin que la transacción deje de ser la misma.
 *
 * Gemelas: dos filas legítimamente idénticas el mismo día (dos panes de $1.500
 * en la misma cuenta) comparten la clave base, así que se les suma un ordinal
 * (#1, #2...) según su orden de aparición dentro del archivo.
 */
final class TransactionFingerprint
{
    public static function base(NormalizedTransaction $t): string
    {
        return implode('|', [
            $t->occurredOn,
            $t->kind->value,
            $t->amount->currency->value,
            $t->amount->minor,
            self::normalize($t->account),
            self::normalize($t->description),
        ]);
    }

    public static function compute(NormalizedTransaction $t, int $ordinal): string
    {
        return hash('sha256', self::base($t) . '#' . $ordinal);
    }

    /** "Verdulería  147 " y "verduleria 147" son la misma descripción. */
    public static function normalize(string $text): string
    {
        return (string) Str::of($text)->lower()->ascii()->squish();
    }
}
