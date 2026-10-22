<?php

namespace App\Services\Ledger;

final readonly class ImportBatchReport
{
    public function __construct(
        public string $label,
        public bool $batchAlreadyImported,
        public int $total,
        public int $new,
        public int $duplicate,
        public ?int $batchId = null,
    ) {
    }
}
