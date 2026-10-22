<?php

namespace App\Services\Fx;

use App\Domain\Budge\BudgeExport;
use App\Domain\Budge\ConversionExtractor;
use App\Domain\Budge\FxConversion as Conversion;
use App\Models\FxConversion;

/**
 * Guarda las conversiones de un export de Budge. Idempotente: el fingerprint es único, así que un export que
 * se solapa con otro (o el mismo archivo dos veces) no duplica nada.
 */
final class FxConversionRecorder
{
    public function __construct(private readonly ConversionExtractor $extractor)
    {
    }

    /** @return array{new: int, existing: int, warnings: list<string>} */
    public function record(BudgeExport $export): array
    {
        $found = $this->extractor->extract($export);
        $new = $existing = 0;

        foreach ($found['conversions'] as $c) {
            $row = FxConversion::query()->firstOrCreate(
                ['fingerprint' => $c->fingerprint()],
                $this->attributes($c),
            );
            $row->wasRecentlyCreated ? $new++ : $existing++;
        }

        return ['new' => $new, 'existing' => $existing, 'warnings' => $found['warnings']];
    }

    /** @return array<string, mixed> */
    private function attributes(Conversion $c): array
    {
        return [
            'occurred_on' => $c->date, 'direction' => $c->direction(),
            'from_account' => $c->fromAccount, 'to_account' => $c->toAccount,
            'from_currency' => $c->from->currency->value, 'from_minor' => $c->from->minor,
            'to_currency' => $c->to->currency->value, 'to_minor' => $c->to->minor,
            'rate' => $c->rate(),
        ];
    }
}
