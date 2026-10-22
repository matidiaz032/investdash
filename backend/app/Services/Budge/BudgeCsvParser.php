<?php

namespace App\Services\Budge;

use App\Domain\Budge\BudgeAccount;
use App\Domain\Budge\BudgeExport;
use App\Domain\Budge\BudgeGoal;
use App\Domain\Budge\BudgeRow;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Services\Ledger\SourceFormatException;
use InvalidArgumentException;

/**
 * Parser PURO del CSV que exporta Budge: recibe texto, devuelve un BudgeExport.
 *
 * Estructura real (verificada con una exportación del 2026-10-14):
 *   1) encabezado: "Format version,Period,User ID" + una fila
 *   2) transacciones      3) cuentas (saldos)      4) goals
 * separadas por una línea "###". Fechas dd-mm-aaaa, montos con punto decimal y SIGNO
 * (negativo = gasto), campos con comas entre comillas.
 *
 * Decisiones:
 *  - Las columnas se leen por NOMBRE, no por posición: si Budge reordena o agrega columnas, no se rompe.
 *  - Si cambia la versión del formato, se corta con un mensaje claro en vez de importar basura.
 *  - Cualquier fila inválida aborta todo el archivo (con el número de línea): mejor nada que datos a medias.
 */
final class BudgeCsvParser
{
    private const SUPPORTED_VERSION = '1';

    public function parse(string $raw): BudgeExport
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw; // BOM

        $sections = explode("\n###\n", $raw);
        if (count($sections) !== 4) {
            throw new SourceFormatException(
                'Se esperaban 4 secciones separadas por "###" (encabezado, transacciones, cuentas, goals) y hay ' . count($sections) . '.'
            );
        }

        $starts = [];
        $consumed = 0;
        foreach ($sections as $i => $s) {
            $starts[$i] = 1 + $consumed;                 // línea (1-based) donde empieza el texto de la sección
            $consumed += substr_count($s, "\n") + 2;     // sus saltos + los de la línea "###"
        }

        [$periodFrom, $periodTo] = $this->parseMeta($sections[0], $starts[0]);

        return new BudgeExport(
            periodFrom: $periodFrom,
            periodTo: $periodTo,
            rows: $this->parseTransactions($sections[1], $starts[1]),
            accounts: $this->parseAccounts($sections[2], $starts[2]),
            goals: $this->parseGoals($sections[3], $starts[3]),
        );
    }

    /** @return array{0: string, 1: string} */
    private function parseMeta(string $text, int $start): array
    {
        $rows = $this->readCsv($text, $start, ['Format version', 'Period'], 'encabezado');
        if (count($rows) !== 1) {
            throw new SourceFormatException('El encabezado debe tener exactamente una fila de datos.');
        }
        ['line' => $line, 'data' => $d] = $rows[0];

        if (trim($d['Format version']) !== self::SUPPORTED_VERSION) {
            throw new SourceFormatException(
                "Línea {$line}: versión de formato '" . trim($d['Format version']) . "' no soportada (se conoce la " . self::SUPPORTED_VERSION . ').'
            );
        }
        if (! preg_match('/^(\d{2}-\d{2}-\d{4})\.\.(\d{2}-\d{2}-\d{4})$/', trim($d['Period']), $m)) {
            throw new SourceFormatException("Línea {$line}: período inválido '" . trim($d['Period']) . "'.");
        }
        $from = $this->date($m[1], $line, 'período (desde)');
        $to = $this->date($m[2], $line, 'período (hasta)');
        if ($from > $to) {
            throw new SourceFormatException("Línea {$line}: el período empieza después de terminar.");
        }

        return [$from, $to];
    }

    /** @return list<BudgeRow> */
    private function parseTransactions(string $text, int $start): array
    {
        $out = [];
        foreach ($this->readCsv($text, $start, ['Date', 'Payment', 'Is paid', 'Amount', 'Currency', 'Account', 'Category'], 'transacciones') as ['line' => $line, 'data' => $d]) {
            $currency = $this->currency($d['Currency'], $line);
            $out[] = new BudgeRow(
                line: $line,
                date: $this->date($d['Date'], $line, 'fecha'),
                payment: trim($d['Payment']),
                paid: $this->bool($d['Is paid'], $line, 'Is paid'),
                amount: $this->money($d['Amount'], $currency, $line, 'monto'),
                account: trim($d['Account']),
                category: trim($d['Category']),
                subcategory: $this->nullable($d['Subcategory'] ?? ''),
                goal: $this->nullable($d['Goal'] ?? ''),
                description: $this->nullable($d['Description'] ?? ''),
            );
            if (end($out)->account === '') {
                throw new SourceFormatException("Línea {$line}: la cuenta es obligatoria.");
            }
        }

        return $out;
    }

    /** @return list<BudgeAccount> */
    private function parseAccounts(string $text, int $start): array
    {
        $out = [];
        $seen = [];
        $required = ['Account', 'Account Balance', 'Available Balance', 'Credit Limit', 'Currency', 'Is savings'];
        foreach ($this->readCsv($text, $start, $required, 'cuentas') as ['line' => $line, 'data' => $d]) {
            $name = trim($d['Account']);
            if ($name === '' || isset($seen[mb_strtolower($name)])) {
                throw new SourceFormatException("Línea {$line}: cuenta vacía o repetida ('{$name}').");
            }
            $seen[mb_strtolower($name)] = true;
            $currency = $this->currency($d['Currency'], $line);
            $out[] = new BudgeAccount(
                name: $name,
                currency: $currency,
                balance: $this->money($d['Account Balance'], $currency, $line, 'saldo'),
                available: $this->money($d['Available Balance'], $currency, $line, 'disponible'),
                creditLimit: $this->money($d['Credit Limit'], $currency, $line, 'límite de crédito'),
                isSavings: $this->bool($d['Is savings'], $line, 'Is savings'),
            );
        }

        return $out;
    }

    /** @return list<BudgeGoal> */
    private function parseGoals(string $text, int $start): array
    {
        $out = [];
        $required = ['Goal', 'Required sum', 'Required sum currency', 'Accumulated sum', 'Accumulated sum currency'];
        foreach ($this->readCsv($text, $start, $required, 'goals') as ['line' => $line, 'data' => $d]) {
            $planned = trim($d['Planned expense date'] ?? '');
            $out[] = new BudgeGoal(
                name: trim($d['Goal']),
                required: $this->money($d['Required sum'], $this->currency($d['Required sum currency'], $line), $line, 'monto requerido'),
                accumulated: $this->money($d['Accumulated sum'], $this->currency($d['Accumulated sum currency'], $line), $line, 'monto acumulado'),
                plannedOn: $planned === '' ? null : $this->date($planned, $line, 'fecha planificada'),
                category: $this->nullable($d['Category'] ?? ''),
                description: $this->nullable($d['Description'] ?? ''),
            );
            if (end($out)->name === '') {
                throw new SourceFormatException("Línea {$line}: la meta necesita nombre.");
            }
        }

        return $out;
    }

    /**
     * Lee una sección CSV (RFC 4180: comillas, comas y saltos dentro de campos) a filas indexadas por nombre de columna.
     *
     * @param  list<string>  $required
     * @return list<array{line: int, data: array<string, string>}>
     */
    private function readCsv(string $text, int $start, array $required, string $section): array
    {
        $leading = strlen($text) - strlen(ltrim($text, "\n"));
        $text = trim($text, "\n");
        if ($text === '') {
            throw new SourceFormatException("La sección de {$section} está vacía (falta hasta el encabezado de columnas).");
        }
        $headerLine = $start + $leading;

        $h = fopen('php://temp', 'r+');
        fwrite($h, $text);
        rewind($h);

        $header = array_map('trim', (array) fgetcsv($h, 0, ',', '"', ''));
        foreach ($required as $col) {
            if (! in_array($col, $header, true)) {
                fclose($h);
                throw new SourceFormatException("Sección de {$section}: falta la columna '{$col}'. Columnas encontradas: " . implode(', ', $header) . '.');
            }
        }

        $rows = [];
        $n = 0;
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $n++;
            if ($r === [null]) {
                continue; // línea en blanco
            }
            if (count($r) !== count($header)) {
                fclose($h);
                throw new SourceFormatException('Línea ' . ($headerLine + $n) . ": {$section} tiene " . count($r) . ' columnas y el encabezado ' . count($header) . '.');
            }
            $rows[] = ['line' => $headerLine + $n, 'data' => array_combine($header, $r)];
        }
        fclose($h);

        return $rows;
    }

    private function date(string $value, int $line, string $what): string
    {
        if (! preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', trim($value), $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            throw new SourceFormatException("Línea {$line}: {$what} inválida '" . trim($value) . "' (se espera dd-mm-aaaa).");
        }

        return "{$m[3]}-{$m[2]}-{$m[1]}";
    }

    private function currency(string $value, int $line): Currency
    {
        $c = Currency::tryFrom(strtoupper(trim($value)));
        if ($c === null) {
            throw new SourceFormatException("Línea {$line}: moneda '" . trim($value) . "' no soportada.");
        }

        return $c;
    }

    private function money(string $value, Currency $currency, int $line, string $what): Money
    {
        try {
            return Money::fromDecimalString(trim($value), $currency);
        } catch (InvalidArgumentException $e) {
            throw new SourceFormatException("Línea {$line}: {$what}: " . $e->getMessage());
        }
    }

    private function bool(string $value, int $line, string $what): bool
    {
        return match (strtolower(trim($value))) {
            'true' => true,
            'false' => false,
            default => throw new SourceFormatException("Línea {$line}: {$what} debe ser true o false (vino '" . trim($value) . "')."),
        };
    }

    private function nullable(string $value): ?string
    {
        $v = trim($value);

        return $v === '' ? null : $v;
    }
}
