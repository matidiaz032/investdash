<?php

namespace App\Domain\Statements;

use App\Domain\Money\Currency;

/**
 * Asigna los montos de una línea a la columna PESOS o DOLARES según su POSICIÓN.
 *
 * En Visa y MasterCard las dos monedas comparten línea y no hay otra forma de saber a cuál
 * pertenece cada número. El texto extraído conserva los espacios y los montos están alineados a
 * la derecha, así que cada columna se identifica por la posición en que TERMINAN sus montos.
 *
 * Calibración: el encabezado "PESOS ... DOLARES" NO sirve (en el texto extraído no está alineado con los
 * montos). Se calibra con una fila que siempre trae los dos montos ("SALDO ANTERIOR"): el primer monto
 * marca el fin de la columna de pesos y el segundo, el de dólares.
 *
 * Un número que no termina cerca de ninguna columna (el "7395,00" dentro de "IVA 21%( 7395,00)") se
 * ignora: es parte de la descripción, no un monto del renglón.
 *
 * Es la parte más frágil del parseo: si el emisor mueve las columnas, los controles de integridad
 * (la suma de los renglones tiene que dar el saldo) lo detectan y el resumen queda en revisión.
 */
final class ColumnScanner
{
    /** Cuántos caracteres puede desviarse el final de un monto respecto de su columna. */
    private const TOLERANCE = 6;

    private function __construct(private readonly int $arsEnd, private readonly int $usdEnd)
    {
    }

    /** Calibra con una línea que tenga (al menos) dos montos: pesos primero, dólares después. */
    public static function calibrate(string $referenceLine): ?self
    {
        $ends = self::amountEnds($referenceLine);
        if (count($ends) < 2) {
            return null;
        }

        return new self($ends[0]['end'], $ends[1]['end']);
    }

    /** @return list<array{currency: Currency, minor: int, raw: string}> */
    public function amounts(string $line): array
    {
        $out = [];
        foreach (self::amountEnds($line) as $a) {
            $dArs = abs($a['end'] - $this->arsEnd);
            $dUsd = abs($a['end'] - $this->usdEnd);
            if (min($dArs, $dUsd) > self::TOLERANCE) {
                continue;   // número dentro de una descripción
            }
            $minor = StatementNumber::toMinor($a['raw']);
            if ($minor === null) {
                continue;
            }
            $out[] = ['currency' => $dArs <= $dUsd ? Currency::ARS : Currency::USD, 'minor' => $minor, 'raw' => $a['raw']];
        }

        return $out;
    }

    /** @return list<array{raw: string, end: int}> cada monto de la línea y la columna (en caracteres) donde termina */
    private static function amountEnds(string $line): array
    {
        if (! preg_match_all('/(?<![\d,.])(' . StatementNumber::PATTERN . ')(?![\d,])/u', $line, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $out = [];
        foreach ($m[1] as [$raw, $bytePos]) {
            $out[] = ['raw' => $raw, 'end' => mb_strlen(substr($line, 0, $bytePos)) + mb_strlen($raw)];
        }

        return $out;
    }
}
