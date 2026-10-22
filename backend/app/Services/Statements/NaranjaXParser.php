<?php

namespace App\Services\Statements;

use App\Domain\Calendar\Month;
use App\Domain\Money\Currency;
use App\Domain\Statements\ParsedStatement;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementDate;
use App\Domain\Statements\StatementIssuer;
use App\Domain\Statements\StatementLine;
use App\Domain\Statements\StatementLineKind;
use App\Domain\Statements\StatementNumber;

/**
 * Resumen de Naranja X. Es el más limpio: el total y el vencimiento están en una frase
 * ("Tu total a pagar es $X y vence el dd/mm/yy"), los consumos en una tabla con columna CUOTA/PLAN
 * y trae un cronograma de "Cuotas futuras".
 *
 * Controles: el total de la frase = el "Total" de la tabla; consumos = suma de los renglones;
 * consumos + otros cargos = total.
 */
final class NaranjaXParser implements StatementParser
{
    private const AMOUNT = StatementNumber::PATTERN;

    public function supports(string $text): bool
    {
        return str_contains($text, 'Tu total a pagar es') && stripos($text, 'naranja') !== false;
    }

    public function parse(string $text): ParsedStatement
    {
        $warnings = [];

        if (! preg_match('/Tu total a pagar es \$\s*(' . self::AMOUNT . ')\s+y vence el (\d{2}\/\d{2}\/\d{2})/su', $text, $m)) {
            throw new StatementParseException('Naranja X: no encontré "Tu total a pagar es $… y vence el …".');
        }
        $headlineTotal = StatementNumber::toMinor($m[1]);
        $dueOn = StatementDate::parse($m[2]);

        $closingOn = $this->closing($text, $dueOn, $warnings);
        $previous = $this->previousBalance($text);

        $lines = [];
        $consumption = 0;
        foreach ($this->block($text, '/^\s*FECHA\s+TARJETA\s+CUPON/u', '/^\s*Otros\s*$/u') as $raw) {
            if (($line = $this->itemLine($raw)) !== null) {
                $lines[] = $line;
                $consumption += $line->amountMinor;
            } elseif (trim($raw) !== '' && ! preg_match('/^[A-ZÁÉÍÓÚÑ ,]+, Titular$/u', trim($raw))) {
                $warnings[] = 'Renglón de consumos que no pude leer: "' . trim($raw) . '"';
            }
        }

        $charges = 0;
        foreach ($this->otherCharges($text) as $c) {
            $lines[] = $c;
            $charges += $c->amountMinor;
        }

        foreach ($this->previousPayments($text) as $p) {
            $lines[] = $p;   // informativo: lo pagado del resumen anterior, no entra en este total
        }

        $tableTotal = preg_match('/^\s*Total\s*\n\s*\$\s*(' . self::AMOUNT . ')/mu', $text, $t) ? StatementNumber::toMinor($t[1]) : null;
        $consumosHeader = preg_match('/Consumos tarjeta de cr.dito de[^\n]*\n\s*\$\s*(' . self::AMOUNT . ')/u', $text, $c) ? StatementNumber::toMinor($c[1]) : null;

        $checks = [new StatementCheck('Consumos + otros cargos = total a pagar', $headlineTotal, $consumption + $charges, 'ARS')];
        if ($tableTotal !== null) {
            $checks[] = new StatementCheck('Total de la tabla = total de la frase', $headlineTotal, $tableTotal, 'ARS');
        } else {
            $warnings[] = 'No encontré el renglón "Total" de la tabla para contrastar.';
        }
        if ($consumosHeader !== null) {
            $checks[] = new StatementCheck('Suma de consumos = subtotal de consumos', $consumosHeader, $consumption, 'ARS');
        }

        // El banco informa su propio cronograma de "Cuotas futuras": se contrasta con lo que proyectan los renglones
        // de cuotas de este resumen. Si coincide, el modelo de ancla (cuota N en el mes de vencimiento M) queda
        // validado contra una fuente externa. Tolerancia de $1 por mes: el banco redondea (octubre difiere $0,11).
        $future = $this->futureInstallments($text);
        foreach ($future as $month => $listed) {
            $checks[] = new StatementCheck("Cuotas futuras de {$month}: el banco = proyección de las cuotas", $listed, $this->projectedInstallments($lines, $dueOn, $month), 'ARS', 100);
        }

        return new ParsedStatement(
            issuer: StatementIssuer::NaranjaX,
            closingOn: $closingOn,
            dueOn: $dueOn,
            balanceDue: ['ARS' => $headlineTotal],
            previousBalance: $previous === null ? [] : ['ARS' => $previous],
            minimumPaymentArs: preg_match('/PAGO MINIMO:\s*\$\s*(' . self::AMOUNT . ')/u', $text, $mp) ? StatementNumber::toMinor($mp[1]) : null,
            lines: $lines,
            checks: $checks,
            futureInstallments: $future,
            warnings: $warnings,
        );
    }

    /**
     * Cuánto debería caer en $month según las cuotas de este resumen: la cuota N vence en el mes de vencimiento
     * del resumen, así que en k meses después le toca la N+k, mientras no pase del total del plan.
     *
     * @param  list<StatementLine>  $lines
     */
    private function projectedInstallments(array $lines, string $dueOn, string $month): int
    {
        $k = Month::diff(substr($dueOn, 0, 7), $month);
        $sum = 0;
        foreach ($lines as $l) {
            if ($l->isInstallmentPlan() && $l->installmentNumber + $k <= $l->installmentTotal) {
                $sum += $l->amountMinor;
            }
        }

        return $k >= 1 ? $sum : 0;
    }

    private function closing(string $text, string $dueOn, array &$warnings): string
    {
        if (preg_match('/El resumen actual cerr\S* el (\d{1,2})\/(\d{2})/u', $text, $m)) {
            return StatementDate::withYearBefore((int) $m[1], (int) $m[2], $dueOn);
        }
        $warnings[] = 'No encontré la fecha de cierre; se estimó como el día 27 del mes anterior al vencimiento.';

        return StatementDate::withYearBefore(27, (int) substr($dueOn, 5, 2) - 1 ?: 12, $dueOn);
    }

    private function previousBalance(string $text): ?int
    {
        return preg_match('/resumen anterior cerr\S* el [\d\/]+,\s*venci\S* el [\d\/]+,\s*por \$\s*(' . self::AMOUNT . ')/su', $text, $m)
            ? StatementNumber::toMinor($m[1]) : null;
    }

    /** @return list<string> las líneas entre dos marcadores (sin incluirlos) */
    private function block(string $text, string $startPattern, string $endPattern): array
    {
        $out = [];
        $inside = false;
        foreach (preg_split('/\R/u', $text) as $line) {
            if (! $inside) {
                $inside = preg_match($startPattern, $line) === 1;

                continue;
            }
            if (preg_match($endPattern, $line)) {
                break;
            }
            $out[] = $line;
        }

        return $out;
    }

    private function itemLine(string $raw): ?StatementLine
    {
        // Compra: fecha, tarjeta, cupón, detalle, CUOTA/PLAN ("09/12" = cuota 9 de 12; "01" = pago único), monto.
        if (preg_match('/^\s*(\d{2}\/\d{2}\/\d{2})\s+(.+?)\s+(\d{1,6})\s+(.+?)\s{2,}(\d{2}(?:\/\d{2})?)\s+(' . self::AMOUNT . ')(?:\s+(' . self::AMOUNT . '))?\s*$/u', $raw, $m)) {
            $plan = str_contains($m[5], '/') ? array_map('intval', explode('/', $m[5])) : null;
            $isInstallment = $plan !== null && $plan[1] > 1;

            return new StatementLine(
                occurredOn: StatementDate::parse($m[1]),
                description: trim($m[4]),
                kind: $isInstallment ? StatementLineKind::Installment : StatementLineKind::Purchase,
                currency: Currency::ARS,
                amountMinor: StatementNumber::toMinor($m[6]),
                installmentNumber: $isInstallment ? $plan[0] : null,
                installmentTotal: $isInstallment ? $plan[1] : null,
                reference: $m[3],
            );
        }

        // Cargo propio del emisor (sin tarjeta ni cupón): "*COMISION POR MANTENIMIENTO DE CUENTA".
        if (preg_match('/^\s*(\d{2}\/\d{2}\/\d{2})\s+(\*.+?)\s{2,}(' . self::AMOUNT . ')\s*$/u', $raw, $m)) {
            return new StatementLine(StatementDate::parse($m[1]), trim($m[2], '* '), StatementLineKind::Fee, Currency::ARS, StatementNumber::toMinor($m[3]));
        }

        return null;
    }

    /** @return list<StatementLine> IVA, sellos y demás cargos entre "Otros cargos" y "Total" */
    private function otherCharges(string $text): array
    {
        $out = [];
        $pendingLabel = null;
        foreach ($this->block($text, '/^\s*cargos:\s*$/u', '/^\s*Total\s*$/u') as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(.*?)\s{2,}(' . self::AMOUNT . ')\s*$/u', $line, $m)) {
                $label = trim(($pendingLabel !== null ? $pendingLabel . ' ' : '') . $m[1]);
                $out[] = new StatementLine(null, $label, StatementLineKind::Tax, Currency::ARS, StatementNumber::toMinor($m[2]));
                $pendingLabel = null;
            } else {
                $pendingLabel = $line;   // "IVA Operaciones Identificadas con *" y el monto viene en la línea siguiente
            }
        }

        return $out;
    }

    /** @return list<StatementLine> */
    private function previousPayments(string $text): array
    {
        $out = [];
        foreach ($this->block($text, '/^\s*Pago del resumen anterior/u', '/^<<<PAGE|\A\z/u') as $raw) {
            if (preg_match('/^\s*(\d{2}\/\d{2}\/\d{2})\s+(PAGO[^\d]*?)\s{2,}(' . self::AMOUNT . ')\s*$/u', $raw, $m)) {
                $out[] = new StatementLine(StatementDate::parse($m[1]), trim($m[2]), StatementLineKind::Payment, Currency::ARS, -StatementNumber::toMinor($m[3]));
            }
        }

        return $out;
    }

    /** @return array<string, int> AAAA-MM => total de cuotas ya comprometidas */
    private function futureInstallments(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            if (preg_match('/^\s*(\p{L}+\/\d{2})\s+\$\s*(' . self::AMOUNT . ')\.?\s*$/u', $line, $m)) {
                try {
                    $out[StatementDate::parseMonth($m[1])] = StatementNumber::toMinor($m[2]);
                } catch (\InvalidArgumentException) {
                    // no era un mes ("Total/26"...): se ignora
                }
            }
        }

        return $out;
    }
}
