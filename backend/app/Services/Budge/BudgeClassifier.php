<?php

namespace App\Services\Budge;

use App\Domain\Budge\BudgeExport;
use App\Domain\Budge\BudgeRow;
use App\Domain\Ledger\NormalizedTransaction;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Money;

/**
 * Convierte las filas crudas de Budge en transacciones del ledger. Es PURO (sin base de datos).
 *
 * Reglas:
 *  - Transferencia = categoría "Transfer". Se excluye TANTO la pata In como la Out, sin intentar
 *    emparejarlas por monto: en transferencias entre monedas (USD -> ARS) o con errores de tipeo
 *    (151.443 vs 151.433) los montos no coinciden, y emparejar por monto descartaría o mezclaría filas.
 *  - El emparejamiento sí se usa como AUDITORÍA: por (fecha, destino) debe haber igual cantidad de
 *    patas In y Out; si no, se agrega una advertencia (no corta la importación).
 *  - Gasto = monto negativo, ingreso = positivo. En el ledger el monto se guarda siempre positivo.
 *  - "Is paid" = false se guarda como pendiente de pago.
 */
final class BudgeClassifier
{
    private const TRANSFER_CATEGORY = 'transfer';
    private const TRANSFER_PATTERN = '/^Transfer to (.+) \((In|Out)\)$/iu';

    public function classify(BudgeExport $export): BudgeClassification
    {
        $transactions = [];
        $transfers = 0;
        $warnings = [];
        /** @var array<string, array{in: int, out: int}> $legs */
        $legs = [];

        foreach ($export->rows as $row) {
            $isPattern = preg_match(self::TRANSFER_PATTERN, $row->payment, $m) === 1;

            if (mb_strtolower($row->category) === self::TRANSFER_CATEGORY) {
                $transfers++;
                if ($isPattern) {
                    $key = $row->date . ' → ' . $m[1];
                    $legs[$key] ??= ['in' => 0, 'out' => 0];
                    $legs[$key][strtolower($m[2])]++;
                }

                continue;
            }

            if ($isPattern) {
                $warnings[] = "Línea {$row->line}: '{$row->payment}' parece una transferencia pero su categoría es '{$row->category}'; se importó como transacción.";
            }
            if ($row->amount->minor === 0) {
                $warnings[] = "Línea {$row->line}: monto cero en '{$row->payment}', se omitió.";

                continue;
            }

            $transactions[] = $this->toTransaction($row);
        }

        foreach ($legs as $key => $count) {
            if ($count['in'] !== $count['out']) {
                $warnings[] = "Transferencias desbalanceadas ({$key}): {$count['in']} entrada(s) y {$count['out']} salida(s).";
            }
        }

        return new BudgeClassification($transactions, $transfers, $warnings);
    }

    private function toTransaction(BudgeRow $row): NormalizedTransaction
    {
        $note = implode(' | ', array_filter([$row->subcategory, $row->description], fn ($p) => $p !== null && $p !== ''));

        return new NormalizedTransaction(
            occurredOn: $row->date,
            kind: $row->amount->minor < 0 ? TransactionKind::Expense : TransactionKind::Income,
            amount: new Money(abs($row->amount->minor), $row->amount->currency),
            account: $row->account,
            category: $row->category === '' ? null : $row->category,
            // Si Budge no trae "concepto", se usa la categoría para que la fila no quede sin descripción.
            description: $row->payment !== '' ? $row->payment : ($row->category !== '' ? $row->category : '(sin descripción)'),
            note: $note === '' ? null : $note,
            pending: ! $row->paid,
        );
    }
}
