<?php

namespace App\Domain\Statements;

/**
 * Montos como los escriben los resúmenes argentinos:
 *   "113.022,66"  miles con punto y coma decimal     "28282,42"  sin separador de miles
 *   "40.433,80-"  negativo con el signo AL FINAL     "-8679,34"  negativo con el signo al principio
 *   "-,--"        casillero vacío (no hay monto)
 * Devuelve la unidad menor (centavos) y nunca pasa por float.
 */
final class StatementNumber
{
    /** Regex de UN monto dentro de una línea (sin anclas). */
    public const PATTERN = '-?\d{1,3}(?:\.\d{3})*,\d{2}-?|-?\d+,\d{2}-?';

    public static function isAmount(string $token): bool
    {
        return preg_match('/^(?:' . self::PATTERN . ')$/', trim($token)) === 1;
    }

    /** @return int|null null si el casillero está vacío ("-,--") */
    public static function toMinor(string $raw): ?int
    {
        $s = trim(str_replace(['$', 'U$S', 'USD', ' '], '', $raw));
        if ($s === '' || preg_match('/^-?,-+-?$/', $s) === 1) {
            return null;
        }
        if (! preg_match('/^(-?)(\d{1,3}(?:\.\d{3})+|\d+),(\d{2})(-?)$/', $s, $m)) {
            throw new \InvalidArgumentException("Monto ilegible: '{$raw}'.");
        }
        $minor = (int) (str_replace('.', '', $m[2]) . $m[3]);

        return ($m[1] === '-') !== ($m[4] === '-') ? -$minor : $minor;
    }
}
