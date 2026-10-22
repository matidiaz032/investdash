<?php

namespace App\Domain\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;

/** Aritmética de meses "AAAA-MM" sin pasar por días (evita los saltos raros de 31 -> 30). */
final class Month
{
    public static function isValid(string $month): bool
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1;
    }

    public static function assertValid(string $month, string $what = 'mes'): void
    {
        if (! self::isValid($month)) {
            throw new InvalidArgumentException("{$what} inválido '{$month}' (se espera AAAA-MM).");
        }
    }

    public static function add(string $month, int $n): string
    {
        self::assertValid($month);
        $index = ((int) substr($month, 0, 4)) * 12 + ((int) substr($month, 5, 2) - 1) + $n;

        return sprintf('%04d-%02d', intdiv($index, 12), ($index % 12) + 1);
    }

    /** Cantidad de meses de $from a $to (negativa si $to es anterior). */
    public static function diff(string $from, string $to): int
    {
        self::assertValid($from);
        self::assertValid($to);

        return (((int) substr($to, 0, 4)) * 12 + (int) substr($to, 5, 2)) - (((int) substr($from, 0, 4)) * 12 + (int) substr($from, 5, 2));
    }

    public static function current(): string
    {
        return (new DateTimeImmutable())->format('Y-m');
    }
}
