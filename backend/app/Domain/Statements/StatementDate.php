<?php

namespace App\Domain\Statements;

use InvalidArgumentException;

/**
 * Fechas como las escriben los resúmenes: "10/08/26", "23.07.26", "23 Jul 26", "30-Jul-26" y los meses
 * escritos ("Septiembre/26"). Siempre devuelve Y-m-d (o AAAA-MM para meses) y valida que la fecha exista.
 */
final class StatementDate
{
    private const MONTHS = [
        'ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12,
    ];

    public static function parse(string $raw): string
    {
        $s = trim($raw);

        if (preg_match('/^(\d{1,2})[\/.](\d{2})[\/.](\d{2,4})$/', $s, $m)) {
            return self::build((int) $m[3], (int) $m[2], (int) $m[1], $raw);
        }
        if (preg_match('/^(\d{1,2})[\s\-]([A-Za-zñÑ]{3,})[\s\-](\d{2,4})$/u', $s, $m)) {
            return self::build((int) $m[3], self::monthNumber($m[2], $raw), (int) $m[1], $raw);
        }

        throw new InvalidArgumentException("Fecha ilegible: '{$raw}'.");
    }

    /** "Septiembre/26" o "Sep-26" => "2026-09". */
    public static function parseMonth(string $raw): string
    {
        if (! preg_match('/^\s*([A-Za-zñÑ]{3,})\s*[\/\-]\s*(\d{2,4})\s*$/u', $raw, $m)) {
            throw new InvalidArgumentException("Mes ilegible: '{$raw}'.");
        }
        $year = (int) $m[2] < 100 ? 2000 + (int) $m[2] : (int) $m[2];

        return sprintf('%04d-%02d', $year, self::monthNumber($m[1], $raw));
    }

    /** Dado un día y mes SIN año (p. ej. "cerró el 27/07") y la fecha de referencia posterior, infiere el año. */
    public static function withYearBefore(int $day, int $month, string $referenceYmd): string
    {
        $refYear = (int) substr($referenceYmd, 0, 4);
        $candidate = self::build($refYear, $month, $day, "{$day}/{$month}");

        return $candidate > $referenceYmd ? self::build($refYear - 1, $month, $day, "{$day}/{$month}") : $candidate;
    }

    private static function monthNumber(string $name, string $raw): int
    {
        $key = mb_strtolower(mb_substr($name, 0, 3));
        // "sep" y "set" son las dos formas habituales de septiembre.
        return self::MONTHS[$key] ?? throw new InvalidArgumentException("Mes desconocido en '{$raw}'.");
    }

    private static function build(int $year, int $month, int $day, string $raw): string
    {
        $year = $year < 100 ? 2000 + $year : $year;
        if (! checkdate($month, $day, $year)) {
            throw new InvalidArgumentException("La fecha '{$raw}' no existe.");
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
