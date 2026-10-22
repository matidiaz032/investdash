<?php

namespace App\Services\Statements;

use App\Domain\Statements\ColumnScanner;
use App\Domain\Statements\ParsedStatement;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementDate;
use App\Domain\Statements\StatementIssuer;
use App\Domain\Statements\StatementLine;
use App\Domain\Statements\StatementLineKind;
use App\Domain\Statements\StatementNumber;

/**
 * Resumen de MasterCard (Banco Provincia). Tiene dos partes:
 *  - RESUMEN CONSOLIDADO: saldo anterior, pagos, total de consumos, comisiones, impuestos y saldo actual,
 *    en dos columnas (pesos y dólares).
 *  - DETALLE DEL MES: cada compra ("COMPRAS DEL MES") y cada cuota ("CUOTAS DEL MES").
 *
 * Controles, por moneda: saldo anterior + movimientos + total de consumos = saldo actual; y la suma del
 * detalle = total de consumos = "TOTAL TITULAR".
 */
final class MastercardParser implements StatementParser
{
    private const AMOUNT = StatementNumber::PATTERN;

    public function supports(string $text): bool
    {
        return str_contains($text, 'Estado del cuenta al') && stripos($text, 'MASTERCARD') !== false;
    }

    public function parse(string $text): ParsedStatement
    {
        $rows = preg_split('/\R/u', $text);
        $warnings = [];

        $closingOn = $this->date($text, '/Estado del cuenta al:\s*(\d{2}-\p{L}{3}-\d{2})/u', 'fecha de cierre ("Estado del cuenta al")');
        $dueOn = $this->date($text, '/Vencimiento actual:\s*(\d{2}-\p{L}{3}-\d{2})/u', 'vencimiento');

        if (! preg_match('/Saldo actual:\s*\$\s*(' . self::AMOUNT . ')\s+U\$S\s+(' . self::AMOUNT . ')/u', $text, $m)) {
            throw new StatementParseException('MasterCard: no encontré "Saldo actual: $ … U$S …".');
        }
        $headerBalance = ['ARS' => StatementNumber::toMinor($m[1]), 'USD' => StatementNumber::toMinor($m[2])];
        $minimum = preg_match('/Pago M\S*nimo:\s*\$\s*(' . self::AMOUNT . ')/u', $text, $m) ? StatementNumber::toMinor($m[1]) : null;

        [$lines, $previous, $final, $consumos] = $this->consolidated($rows, $warnings);
        [$items, $titular] = $this->detail($rows, $warnings);

        $checks = [];
        foreach (['ARS', 'USD'] as $cur) {
            $others = array_sum(array_map(fn (StatementLine $l) => $l->currency->value === $cur ? $l->amountMinor : 0, $lines));
            $checks[] = new StatementCheck("Saldo anterior + movimientos + consumos = saldo actual ({$cur})", $final[$cur] ?? 0, $others + ($consumos[$cur] ?? 0), $cur);

            $detail = array_sum(array_map(fn (StatementLine $l) => $l->currency->value === $cur ? $l->amountMinor : 0, $items));
            $checks[] = new StatementCheck("Suma del detalle = total de consumos ({$cur})", $consumos[$cur] ?? 0, $detail, $cur);
            if (isset($titular[$cur])) {
                $checks[] = new StatementCheck("TOTAL TITULAR = total de consumos ({$cur})", $consumos[$cur] ?? 0, $titular[$cur], $cur);
            }
            $checks[] = new StatementCheck("Saldo del encabezado = saldo del resumen ({$cur})", $headerBalance[$cur], $final[$cur] ?? 0, $cur);
        }

        return new ParsedStatement(
            issuer: StatementIssuer::Mastercard,
            closingOn: $closingOn,
            dueOn: $dueOn,
            balanceDue: $headerBalance,
            previousBalance: $previous,
            minimumPaymentArs: $minimum,
            lines: array_merge($lines, $items),
            checks: $checks,
            futureInstallments: $this->futureInstallments($rows),
            warnings: $warnings,
        );
    }

    private function date(string $text, string $pattern, string $what): string
    {
        if (! preg_match($pattern, $text, $m)) {
            throw new StatementParseException("MasterCard: no encontré la {$what}.");
        }

        return StatementDate::parse($m[1]);
    }

    /**
     * @return array{0: list<StatementLine>, 1: array<string, int>, 2: array<string, int>, 3: array<string, int>}
     *         renglones (sin consumos), saldo anterior, saldo actual y total de consumos, por moneda
     */
    private function consolidated(array $rows, array &$warnings): array
    {
        $start = $this->indexOf($rows, '/RESUMEN CONSOLIDADO/u');
        $refIdx = $this->indexOf($rows, '/^\s*SALDO ANTERIOR/u');
        $scanner = $refIdx === null ? null : ColumnScanner::calibrate($rows[$refIdx]);
        if ($start === null || $scanner === null) {
            throw new StatementParseException('MasterCard: no pude leer el RESUMEN CONSOLIDADO (falta SALDO ANTERIOR con los dos montos).');
        }

        $lines = [];
        $previous = $final = $consumos = [];
        for ($i = $start + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            if (preg_match('/^\s*PAGO MINIMO/u', $row)) {
                break;
            }
            $amounts = $scanner->amounts($row);
            if ($amounts === [] || trim($row) === '') {
                continue;
            }
            $label = $this->label($row);

            if (preg_match('/^SALDO ANTERIOR/u', $label)) {
                foreach ($amounts as $a) {
                    $previous[$a['currency']->value] = $a['minor'];
                    $lines[] = new StatementLine(null, 'Saldo anterior', StatementLineKind::Balance, $a['currency'], $a['minor']);
                }
            } elseif (preg_match('/^SALDO ACTUAL/u', $label)) {
                foreach ($amounts as $a) {
                    $final[$a['currency']->value] = $a['minor'];
                }
            } elseif (preg_match('/^TOTAL CONSUMOS DEL MES/u', $label)) {
                foreach ($amounts as $a) {
                    $consumos[$a['currency']->value] = $a['minor'];
                }
            } elseif (preg_match('/^(SALDO PENDIENTE|SUBTOTAL)/u', $label)) {
                continue;   // subtotales: no son movimientos
            } else {
                $date = preg_match('/^\s*(\d{2}-\p{L}{3}-\d{2})\s/u', $row, $d) ? StatementDate::parse($d[1]) : null;
                foreach ($amounts as $a) {
                    $lines[] = new StatementLine($date, $label, $this->kind($label), $a['currency'], $a['minor']);
                }
            }
        }

        return [$lines, $previous, $final, $consumos];
    }

    /**
     * @return array{0: list<StatementLine>, 1: array<string, int>} renglones del detalle y TOTAL TITULAR por moneda
     */
    private function detail(array $rows, array &$warnings): array
    {
        $start = $this->indexOf($rows, '/^DETALLE DEL MES/u');
        $totalIdx = $this->indexOf($rows, '/TOTAL TITULAR/u');
        $scanner = $totalIdx === null ? null : ColumnScanner::calibrate($rows[$totalIdx]);
        if ($start === null || $scanner === null) {
            throw new StatementParseException('MasterCard: no pude leer el DETALLE DEL MES (falta TOTAL TITULAR con los dos montos).');
        }

        $titular = [];
        foreach ($scanner->amounts($rows[$totalIdx]) as $a) {
            $titular[$a['currency']->value] = $a['minor'];
        }

        $items = [];
        $inInstallments = false;
        for ($i = $start + 1; $i < $totalIdx; $i++) {
            $row = $rows[$i];
            if (preg_match('/COMPRAS DEL MES/u', $row)) {
                $inInstallments = false;

                continue;
            }
            if (preg_match('/CUOTAS DEL MES/u', $row)) {
                $inInstallments = true;

                continue;
            }
            if (! preg_match('/^\s*(\d{2}-\p{L}{3}-\d{2})\s+(.+?)\s+(\d{5})\b/u', $row, $m)) {
                continue;
            }

            $number = $total = null;
            $desc = $m[2];
            if ($inInstallments && preg_match('/\s(\d{2})\/(\d{2})\s*$/u', $desc, $c)) {
                [$number, $total] = [(int) $c[1], (int) $c[2]];
                $desc = preg_replace('/\s+\d{2}\/\d{2}\s*$/u', '', $desc);
            }
            $desc = trim(preg_replace('/\s*\([^)]*\)/u', '', $desc));   // "(USA,USD, 20,00)" es país/moneda/monto original

            $amounts = $scanner->amounts($row);
            if ($amounts === []) {
                $warnings[] = 'Renglón del detalle sin monto legible: "' . trim($row) . '"';

                continue;
            }
            foreach ($amounts as $a) {
                $items[] = new StatementLine(
                    StatementDate::parse($m[1]), $desc,
                    $number !== null && $total > 1 ? StatementLineKind::Installment : StatementLineKind::Purchase,
                    $a['currency'], $a['minor'], $number, $total, $m[3],
                );
            }
        }

        return [$items, $titular];
    }

    /** Descripción de un renglón del consolidado: sin fecha inicial ni montos. */
    private function label(string $row): string
    {
        $t = preg_replace('/^\s*\d{2}-\p{L}{3}-\d{2}\s+/u', '', $row);

        return trim((string) preg_split('/\s{2,}/u', trim($t))[0]);
    }

    private function kind(string $label): StatementLineKind
    {
        return match (true) {
            (bool) preg_match('/SU PAGO/u', $label) => StatementLineKind::Payment,
            (bool) preg_match('/^(DEV|TRANSFER|BONIF)/u', $label) => StatementLineKind::Credit,
            (bool) preg_match('/INTERES/u', $label) => StatementLineKind::Interest,
            (bool) preg_match('/^COMI/u', $label) => StatementLineKind::Fee,
            (bool) preg_match('/IMPUESTO|PERCEP|PERC /u', $label) => StatementLineKind::Tax,
            default => StatementLineKind::Other,
        };
    }

    /** @return array<string, int> AAAA-MM => total de cuotas a vencer (solo meses con monto) */
    private function futureInstallments(array $rows): array
    {
        $idx = $this->indexOf($rows, '/^\s*Cuotas a vencer/u');
        if ($idx === null || ! isset($rows[$idx + 1])) {
            return [];
        }
        preg_match_all('/(\p{L}+-\d{2})/u', $rows[$idx], $months);
        preg_match_all('/\$\s*(' . self::AMOUNT . ')/u', $rows[$idx + 1], $amounts);

        $out = [];
        foreach ($months[1] as $k => $label) {
            if (isset($amounts[1][$k])) {
                try {
                    $out[StatementDate::parseMonth($label)] = StatementNumber::toMinor($amounts[1][$k]);
                } catch (\InvalidArgumentException) {
                    // no era un mes
                }
            }
        }

        return $out;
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
