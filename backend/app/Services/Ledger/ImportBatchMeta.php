<?php

namespace App\Services\Ledger;

/** Identidad de un lote de importación (lo que viene "afuera" de las filas). */
final readonly class ImportBatchMeta
{
    public function __construct(
        public string $source,          // 'budge_csv' | 'notion_bootstrap'
        public string $label,
        public string $exportedOn,      // Y-m-d: fecha de exportación, identifica el lote
        public string $contentSha256,   // hash del contenido de origen
        public ?string $rangeFrom = null,   // período que declara el origen; si falta, se deduce de las filas
        public ?string $rangeTo = null,
    ) {
    }
}
