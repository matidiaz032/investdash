<?php

namespace App\Services\Fund;

use App\Models\FundBalance;
use App\Models\Setting;
use App\Services\Fx\FxQuote;
use App\Services\Fx\FxRateService;

/** Cuánto hay hoy en el fondo de emergencia (en pesos, con la cotización dada) y cuál es la meta. */
final class FundProgressService
{
    public function __construct(private readonly FxRateService $fx)
    {
    }

    /** @return array{current_minor: int, target_minor: int} */
    public function current(FxQuote $quote): array
    {
        $current = 0;
        foreach (FundBalance::query()->with('instrument')->get() as $b) {
            $current += $this->fx->toArs($b->money(), $quote)->minor;
        }

        return ['current_minor' => $current, 'target_minor' => (int) Setting::read('fund.target_minor', 0)];
    }

    /** Completo = hay meta cargada y el saldo la alcanzó. */
    public function isComplete(FxQuote $quote): bool
    {
        $p = $this->current($quote);

        return $p['target_minor'] > 0 && $p['current_minor'] >= $p['target_minor'];
    }
}
