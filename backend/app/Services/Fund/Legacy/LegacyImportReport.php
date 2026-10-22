<?php

namespace App\Services\Fund\Legacy;

use App\Domain\Money\Money;

final readonly class LegacyImportReport
{
    /**
     * @param  array<string, array{ledger: Money, balance: Money, delta: Money}>  $reconciliation  por key de instrumento
     * @param  list<int>  $orphanLegacyIds  aportes en la base que ya no están en el archivo (no se borran)
     */
    public function __construct(
        public bool $skipped,
        public int $rev,
        public int $contributions,
        public array $reconciliation,
        public array $orphanLegacyIds = [],
    ) {
    }
}
