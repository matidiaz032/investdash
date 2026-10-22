<?php

namespace Tests\Concerns;

use App\Domain\Ledger\NormalizedTransaction;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Services\Ledger\ImportBatchMeta;
use App\Services\Ledger\LedgerImporter;

/** Arma transacciones de prueba pasando por el importador real (así se ejercita concept_key, cuentas y categorías). */
trait BuildsLedger
{
    private int $ledgerBatch = 0;

    /**
     * @param  list<array{0: string, 1: string, 2: int, 3: string, 4: ?string}>  $rows  [fecha, descripción, monto (unidad menor), cuenta, categoría]
     */
    protected function ledger(array $rows, TransactionKind $kind = TransactionKind::Expense, Currency $currency = Currency::ARS): void
    {
        $this->ledgerBatch++;
        $txs = array_map(fn ($r) => new NormalizedTransaction($r[0], $kind, new Money($r[2], $currency), $r[3], $r[4], $r[1]), $rows);

        app(LedgerImporter::class)->import(
            new ImportBatchMeta('test', 'lote ' . $this->ledgerBatch, '2026-10-14', str_pad((string) $this->ledgerBatch, 64, '0', STR_PAD_LEFT)),
            $txs,
        );
    }
}
