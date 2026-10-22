<?php

namespace App\Services\Ledger;

use App\Domain\Classification\ConceptKey;
use App\Domain\Ledger\NormalizedTransaction;
use App\Domain\Ledger\TransactionFingerprint;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Persiste un lote de transacciones ya normalizadas. No sabe de CSV ni de Notion:
 * recibe NormalizedTransaction, así que sirve para cualquier origen.
 *
 * Idempotencia en dos niveles:
 *  1. Lote: (source, exported_on, content_sha256) ya importado -> no se hace nada.
 *  2. Fila: el fingerprint es único; una fila ya existente (aunque venga en un lote
 *     distinto, por ejemplo un rango que se solapa) se cuenta como duplicada y se ignora.
 *
 * Todo ocurre en una transacción: o entra el lote completo o no entra nada.
 */
final class LedgerImporter
{
    /** Tamaño de los bloques para consultar fingerprints existentes (evita IN gigantes). */
    private const CHUNK = 200;

    /** @param  iterable<NormalizedTransaction>  $rows */
    public function import(ImportBatchMeta $meta, iterable $rows, int $transfersExcluded = 0): ImportBatchReport
    {
        $existing = ImportBatch::query()
            ->where('source', $meta->source)
            ->where('exported_on', $meta->exportedOn)
            ->where('content_sha256', $meta->contentSha256)
            ->first();

        if ($existing !== null) {
            return new ImportBatchReport($meta->label, true, $existing->rows_total, 0, $existing->rows_total, $existing->id);
        }

        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);

        return DB::transaction(function () use ($meta, $rows, $transfersExcluded) {
            $fingerprinted = $this->fingerprint($rows);
            $known = $this->existingFingerprints(array_keys($fingerprinted));

            $batch = ImportBatch::query()->create([
                'source' => $meta->source,
                'label' => $meta->label,
                'exported_on' => $meta->exportedOn,
                'range_from' => $meta->rangeFrom ?? ($rows === [] ? null : min(array_map(fn ($r) => $r->occurredOn, $rows))),
                'range_to' => $meta->rangeTo ?? ($rows === [] ? null : max(array_map(fn ($r) => $r->occurredOn, $rows))),
                'content_sha256' => $meta->contentSha256,
                'rows_total' => count($rows),
                'rows_new' => 0,
                'rows_duplicate' => 0,
                'rows_transfer' => $transfersExcluded,
                'imported_at' => now(),
            ]);

            $accounts = [];
            $categories = [];
            $toInsert = [];
            $duplicates = 0;
            $now = now();

            foreach ($fingerprinted as $fingerprint => $t) {
                if (isset($known[$fingerprint])) {
                    $duplicates++;

                    continue;
                }
                $toInsert[] = [
                    'import_batch_id' => $batch->id,
                    'account_id' => $accounts[$t->account] ??= Account::query()->firstOrCreate(['name' => trim($t->account)])->id,
                    'category_id' => $t->category === null || trim($t->category) === ''
                        ? null
                        : ($categories[$t->category] ??= Category::query()->firstOrCreate(['name' => trim($t->category)])->id),
                    'occurred_on' => $t->occurredOn,
                    'kind' => $t->kind->value,
                    'amount_minor' => $t->amount->minor,
                    'currency' => $t->amount->currency->value,
                    'description' => $t->description,
                    'concept_key' => ConceptKey::from($t->description),
                    'note' => $t->note,
                    'is_pending' => $t->pending,
                    'fingerprint' => $fingerprint,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($toInsert, self::CHUNK) as $chunk) {
                Transaction::query()->insert($chunk);
            }

            $batch->update(['rows_new' => count($toInsert), 'rows_duplicate' => $duplicates]);

            return new ImportBatchReport($meta->label, false, count($rows), count($toInsert), $duplicates, $batch->id);
        });
    }

    /**
     * Asigna a cada fila su fingerprint, numerando las gemelas (#1, #2...) por orden de aparición.
     *
     * @param  list<NormalizedTransaction>  $rows
     * @return array<string, NormalizedTransaction> fingerprint => fila
     */
    private function fingerprint(array $rows): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $t) {
            $base = TransactionFingerprint::base($t);
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $out[TransactionFingerprint::compute($t, $seen[$base])] = $t;
        }

        return $out;
    }

    /**
     * @param  list<string>  $fingerprints
     * @return array<string, true>
     */
    private function existingFingerprints(array $fingerprints): array
    {
        $known = [];
        foreach (array_chunk($fingerprints, self::CHUNK) as $chunk) {
            foreach (Transaction::query()->whereIn('fingerprint', $chunk)->pluck('fingerprint') as $fp) {
                $known[$fp] = true;
            }
        }

        return $known;
    }
}
