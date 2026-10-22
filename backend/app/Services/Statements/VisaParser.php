<?php

namespace App\Services\Statements;

use App\Domain\Money\Currency;
use App\Domain\Statements\ColumnScanner;
use App\Domain\Statements\ParsedStatement;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementDate;
use App\Domain\Statements\StatementIssuer;
use App\Domain\Statements\StatementLine;
use App\Domain\Statements\StatementLineKind;
use App\Domain\Statements\StatementNumber;

/**
 * Resumen de Visa (Banco Provincia). Dos columnas de montos, PESOS y DOLARES, que comparten línea:
 * se separan por posición (ColumnScanner).
 *
 * Controles, por moneda: saldo anterior + todos los renglones = SALDO ACTUAL; suma de consumos =
 * "Total Consumos"; y el saldo del encabezado coincide con el del pie.
 */
final class VisaParser implements StatementParser
{
    private const AMOUNT = StatementNumber::PATTERN;

    public function supports(string $text): bool
    {
        return str_contains($text, 'CIERRE ACTUAL:') && str_contains($text, 'DETALLE DE TRANSACCION');
    }

    public function parse(string $text): ParsedStatement
    {
        $rows = preg_split('/\R/u', $text);
        $warnings = [];

        if (! preg_match('/CIERRE ACTUAL:\s*(\d{1,2} \p{L}{3} \d{2})/u', $text, $m)) {
            throw new StatementParseException('Visa: no encontré "CIERRE ACTUAL".');
        }
        $closingOn = StatementDate::parse($m[1]);

        [$dueOn, $headerBalances, $headerMin] = $this->dueLine($rows);

        $headerIdx = $this->indexOf($rows, '/DETALLE DE TRANSACCION/u');
        if ($headerIdx === null) {
            throw new StatementParseException('Visa: no encontré la tabla de transacciones.');
        }
        // Las columnas se calibran con la fila SALDO ANTERIOR, que siempre trae pesos y dólares.
        $refIdx = $this->indexOf($rows, '/^\s*SALDO ANTERIOR/u');
        $scanner = $refIdx === null ? null : ColumnScanner::calibrate($rows[$refIdx]);
        if ($scanner === null) {
            throw new StatementParseException('Visa: no pude calibrar las columnas (falta la fila SALDO ANTERIOR con los dos montos).');
        }

        $lines = [];
        $previous = [];
        $consumptionTotals = [];
        $final = [];
        $minimum = $headerMin;

        for ($i = $headerIdx + 1; $i < count($rows); $i++) {
            $row = $rows[$i];

            if (preg_match('/SALDO ACTUAL\s+\$\s+(' . self::AMOUNT . ')(?:\s+U\$S\s+(' . self::AMOUNT . '))?/u', $row, $m)) {
                $final = ['ARS' => StatementNumber::toMinor($m[1]), 'USD' => isset($m[2]) ? StatementNumber::toMinor($m[2]) : 0];

                continue;
            }
            if (preg_match('/PAGO MINIMO\s+\$\s+(' . self::AMOUNT . ')/u', $row, $m)) {
                $minimum = StatementNumber::toMinor($m[1]);

                break;   // lo que sigue es texto legal y ofertas de financiación
            }
            if (preg_match('/^\s*SALDO ANTERIOR/u', $row)) {
                foreach ($scanner->amounts($row) as $a) {
                    $previous[$a['currency']->value] = $a['minor'];
                    $lines[] = new StatementLine(null, 'Saldo anterior', StatementLineKind::Balance, $a['currency'], $a['minor']);
                }

                continue;
            }
            if (preg_match('/Total Consumos/u', $row)) {
                foreach ($scanner->amounts($row) as $a) {
                    $consumptionTotals[$a['currency']->value] = $a['minor'];
                }

                continue;
            }
            if (preg_match('/^\s*(\d{2}\.\d{2}\.\d{2})\s+(.*)$/u', $row, $m)) {
                foreach ($this->transaction($m[1], $m[2], $row, $scanner) as $l) {
                    $lines[] = $l;
                }
            }
        }

        if ($final === []) {
            throw new StatementParseException('Visa: no encontré "SALDO ACTUAL".');
        }

        return new ParsedStatement(
            issuer: StatementIssuer::Visa,
            closingOn: $closingOn,
            dueOn: $dueOn,
            balanceDue: $final,
            previousBalance: $previous,
            minimumPaymentArs: $minimum,
            lines: $lines,
            checks: $this->checks($lines, $final, $consumptionTotals, $headerBalances),
            warnings: $warnings,
        );
    }

    /** @return array{0: string, 1: array<string, int>, 2: ?int} vencimiento, saldos del encabezado y pago mínimo */
    private function dueLine(array $rows): array
    {
        $idx = $this->indexOf($rows, '/^VENCIMIENTO\s+SALDO/u');
        if ($idx === null || ! isset($rows[$idx + 1])) {
            throw new StatementParseException('Visa: no encontré la línea de VENCIMIENTO.');
        }
        $tokens = preg_split('/\s+/', trim($rows[$idx + 1]));
        // "03 Ago 26 43.562,74 0,00 6.426,00 -,--"  => fecha (3 tokens) + saldo $ + saldo U$S + mínimo $ + mínimo U$S
        if (count($tokens) < 7) {
            throw new StatementParseException('Visa: la línea de vencimiento no tiene el formato esperado.');
        }
        $due = StatementDate::parse(implode(' ', array_slice($tokens, 0, 3)));

        return [
            $due,
            ['ARS' => StatementNumber::toMinor($tokens[3]) ?? 0, 'USD' => StatementNumber::toMinor($tokens[4]) ?? 0],
            StatementNumber::toMinor($tokens[5]),
        ];
    }

    /** @return list<StatementLine> */
    private function transaction(string $dateRaw, string $rest, string $fullRow, ColumnScanner $scanner): array
    {
        $amounts = $scanner->amounts($fullRow);
        if ($amounts === []) {
            return [];
        }

        // Comprobante opcional ("001735*", "743267K") y descripción hasta el primer hueco grande.
        $reference = null;
        if (preg_match('/^(\d{5,6}[\*A-Z]?)\s+(.*)$/u', $rest, $m)) {
            $reference = $m[1];
            $rest = $m[2];
        }
        $desc = trim((string) preg_split('/\s{2,}/u', trim($rest))[0]);
        $number = $total = null;
        if (preg_match('/Cuota\s+(\d{2})\/(\d{2})/u', $rest, $m)) {
            [$number, $total] = [(int) $m[1], (int) $m[2]];
        }

        $kind = match (true) {
            (bool) preg_match('/SU PAGO/u', $desc) => StatementLineKind::Payment,
            (bool) preg_match('/TRANSFERENCIA DEUDA|DEVOLUCION|BONIF/u', $desc) => StatementLineKind::Credit,
            (bool) preg_match('/INTERES/u', $desc) => StatementLineKind::Interest,
            (bool) preg_match('/IMPUESTO|IIBB|IVA|DB\.RG|PERCEP|SELLOS/u', $desc) => StatementLineKind::Tax,
            $number !== null && $total > 1 => StatementLineKind::Installment,
            default => StatementLineKind::Purchase,
        };

        $occurredOn = StatementDate::parse($dateRaw);
        $out = [];
        foreach ($amounts as $a) {
            $out[] = new StatementLine(
                $occurredOn, $desc, $kind, $a['currency'], $a['minor'],
                $kind === StatementLineKind::Installment ? $number : null,
                $kind === StatementLineKind::Installment ? $total : null,
                $reference,
            );
        }

        return $out;
    }

    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, int>  $final
     * @param  array<string, int>  $consumptionTotals
     * @param  array<string, int>  $headerBalances
     * @return list<StatementCheck>
     */
    private function checks(array $lines, array $final, array $consumptionTotals, array $headerBalances): array
    {
        $checks = [];
        foreach (['ARS', 'USD'] as $cur) {
            $sum = array_sum(array_map(fn (StatementLine $l) => $l->currency->value === $cur ? $l->amountMinor : 0, $lines));
            $checks[] = new StatementCheck("Saldo anterior + movimientos = saldo actual ({$cur})", $final[$cur] ?? 0, $sum, $cur);

            if (isset($consumptionTotals[$cur])) {
                $consumption = array_sum(array_map(
                    fn (StatementLine $l) => $l->currency->value === $cur && in_array($l->kind, [StatementLineKind::Purchase, StatementLineKind::Installment], true) ? $l->amountMinor : 0,
                    $lines
                ));
                $checks[] = new StatementCheck("Suma de consumos = Total Consumos ({$cur})", $consumptionTotals[$cur], $consumption, $cur);
            }
            $checks[] = new StatementCheck("Saldo del encabezado = saldo del pie ({$cur})", $final[$cur] ?? 0, $headerBalances[$cur] ?? 0, $cur);
        }

        return $checks;
    }

    private function indexOf(array $rows, string $pattern): ?int
    {
        foreach ($rows as $i => $row) {
            if (preg_match($pattern, $row)) {
                return $i;
            }
        }

        return null;
    }
}
