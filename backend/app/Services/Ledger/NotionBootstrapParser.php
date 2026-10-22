<?php

namespace App\Services\Ledger;

use App\Domain\Ledger\NormalizedTransaction;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Lee el archivo de bootstrap con los gastos históricos exportados de la base
 * "💸 Gastos" de Notion (que ya venían procesados desde Budge) y los convierte
 * a NormalizedTransaction agrupados por lote.
 *
 * Es un parser PURO: recibe texto, devuelve objetos, no toca base de datos ni disco.
 * Eso lo hace trivial de testear.
 *
 * Formato (una fila por línea, separador '¦'):
 *   fecha ¦ tipo(G|I) ¦ moneda ¦ monto ¦ cuenta ¦ categoría ¦ descripción ¦ nota ¦ pendiente(0|1) ¦ lote
 * y líneas de cabecera '#batch|<n>|<etiqueta>' que definen los lotes.
 */
final class NotionBootstrapParser
{
    private const SEPARATOR = '¦';
    private const COLUMNS = 10;

    /** @return list<array{meta: ImportBatchMeta, rows: list<NormalizedTransaction>}> */
    public function parse(string $raw): array
    {
        $labels = [];
        $rowsByBatch = [];
        $linesByBatch = [];

        foreach (preg_split('/\R/u', $raw) as $i => $line) {
            $n = $i + 1;
            if (trim($line) === '') {
                continue;
            }
            if (str_starts_with($line, '#batch|')) {
                $parts = explode('|', $line, 3);
                if (count($parts) !== 3 || trim($parts[1]) === '' || trim($parts[2]) === '') {
                    throw new SourceFormatException("Línea {$n}: cabecera #batch inválida.");
                }
                $labels[trim($parts[1])] = trim($parts[2]);

                continue;
            }
            if (str_starts_with($line, '#')) {
                continue; // comentario
            }

            $cols = explode(self::SEPARATOR, $line);
            if (count($cols) !== self::COLUMNS) {
                throw new SourceFormatException("Línea {$n}: se esperaban " . self::COLUMNS . ' columnas y hay ' . count($cols) . '.');
            }
            [$date, $type, $currency, $amount, $account, $category, $description, $note, $pending, $batchKey] = array_map('trim', $cols);

            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                throw new SourceFormatException("Línea {$n}: fecha inválida '{$date}'.");
            }
            $kind = match ($type) {
                'G' => TransactionKind::Expense,
                'I' => TransactionKind::Income,
                default => throw new SourceFormatException("Línea {$n}: tipo '{$type}' desconocido (G o I)."),
            };
            $cur = Currency::tryFrom($currency);
            if ($cur === null || $cur === Currency::USDT) {
                throw new SourceFormatException("Línea {$n}: moneda '{$currency}' no soportada.");
            }
            try {
                $money = Money::fromDecimalString($amount, $cur);
            } catch (InvalidArgumentException $e) {
                throw new SourceFormatException("Línea {$n}: {$e->getMessage()}");
            }
            if ($money->minor <= 0) {
                throw new SourceFormatException("Línea {$n}: el monto debe ser positivo ('{$amount}').");
            }
            if ($account === '' || $description === '') {
                throw new SourceFormatException("Línea {$n}: cuenta y descripción son obligatorias.");
            }
            if (! isset($labels[$batchKey])) {
                throw new SourceFormatException("Línea {$n}: el lote '{$batchKey}' no está declarado con #batch.");
            }

            $rowsByBatch[$batchKey][] = new NormalizedTransaction(
                occurredOn: $date,
                kind: $kind,
                amount: $money,
                account: $account,
                category: $category === '' ? null : $category,
                description: $description,
                note: $note === '' ? null : $note,
                pending: $pending === '1',
            );
            $linesByBatch[$batchKey][] = $line;
        }

        $out = [];
        foreach ($rowsByBatch as $batchKey => $rows) {
            $label = $labels[$batchKey];
            if (! preg_match('/^(\d{4}-\d{2}-\d{2})\b/', $label, $m)) {
                throw new SourceFormatException("El lote '{$label}' debe empezar con su fecha de exportación (AAAA-MM-DD).");
            }
            $lines = $linesByBatch[$batchKey];
            sort($lines); // el hash no depende del orden de las filas
            $out[] = [
                'meta' => new ImportBatchMeta('notion_bootstrap', $label, $m[1], hash('sha256', implode("\n", $lines))),
                'rows' => $rows,
            ];
        }

        return $out;
    }
}
