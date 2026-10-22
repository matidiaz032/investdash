<?php

namespace App\Services\Budge;

use App\Services\Ledger\ImportBatchReport;

final readonly class BudgeImportReport
{
    /** @param  list<string>  $warnings */
    public function __construct(
        public ImportBatchReport $ledger,
        public int $transfersExcluded,
        public array $warnings,
        public int $accountsRecorded,
        public int $goalsRecorded,
        public string $periodFrom,
        public string $periodTo,
        public int $conversionsNew = 0,
    ) {
    }
}
