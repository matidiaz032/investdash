<?php

namespace App\Services\Budge;

use App\Services\Fx\FxConversionRecorder;
use App\Services\Ledger\ImportBatchMeta;
use App\Services\Ledger\LedgerImporter;
use App\Services\Ledger\SourceFormatException;
use Illuminate\Support\Facades\DB;

/**
 * Orquesta la importación de un CSV de Budge: parsear -> clasificar -> persistir.
 *
 * Cada pieza hace UNA cosa y se inyecta por constructor:
 *   BudgeCsvParser     texto -> BudgeExport            (puro)
 *   BudgeClassifier    BudgeExport -> transacciones    (puro)
 *   LedgerImporter     persiste + idempotencia         (base de datos)
 *   SnapshotRecorder   saldos y metas del lote         (base de datos)
 *   FxConversionRecorder  conversiones USD↔ARS reales  (base de datos, idempotente por conversión)
 * El service solo las coordina y define el límite transaccional: o entra todo el lote
 * (transacciones + saldos + metas) o no entra nada.
 */
final class BudgeImportService
{
    public function __construct(
        private readonly BudgeCsvParser $parser,
        private readonly BudgeClassifier $classifier,
        private readonly LedgerImporter $ledger,
        private readonly SnapshotRecorder $snapshots,
        private readonly FxConversionRecorder $conversions,
    ) {
    }

    /**
     * @param  string  $exportedOn  fecha (Y-m-d) en que se exportó: identifica el lote
     */
    public function import(string $raw, string $exportedOn, ?string $label = null): BudgeImportReport
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $exportedOn) || ! checkdate((int) substr($exportedOn, 5, 2), (int) substr($exportedOn, 8, 2), (int) substr($exportedOn, 0, 4))) {
            throw new SourceFormatException("Fecha de exportación inválida: '{$exportedOn}' (se espera AAAA-MM-DD).");
        }

        $export = $this->parser->parse($raw);
        $classification = $this->classifier->classify($export);

        $meta = new ImportBatchMeta(
            source: 'budge_csv',
            label: $label ?? sprintf('Budge %s al %s (export %s)', date('d-m', strtotime($export->periodFrom)), date('d-m', strtotime($export->periodTo)), $exportedOn),
            exportedOn: $exportedOn,
            contentSha256: hash('sha256', $raw),
            rangeFrom: $export->periodFrom,
            rangeTo: $export->periodTo,
        );

        return DB::transaction(function () use ($meta, $export, $classification) {
            $ledger = $this->ledger->import($meta, $classification->transactions, $classification->transfers);

            $accounts = $goals = 0;
            if (! $ledger->batchAlreadyImported) {
                [$accounts, $goals] = $this->snapshots->record($ledger->batchId, $export->accounts, $export->goals);
            }

            // Aunque el lote ya estuviera importado, las conversiones se registran (idempotente): así un export viejo
            // reimportado completa el historial de cotizaciones.
            $fx = $this->conversions->record($export);

            return new BudgeImportReport(
                ledger: $ledger,
                transfersExcluded: $classification->transfers,
                warnings: array_merge($classification->warnings, $fx['warnings']),
                accountsRecorded: $accounts,
                goalsRecorded: $goals,
                conversionsNew: $fx['new'],
                periodFrom: $export->periodFrom,
                periodTo: $export->periodTo,
            );
        });
    }
}
