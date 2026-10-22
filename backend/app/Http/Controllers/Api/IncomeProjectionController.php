<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Services\Income\IncomeCalculator;
use App\Services\Income\IncomeCollectionService;
use App\Services\Income\IncomeEstimate;
use App\Services\Income\IncomeParams;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncomeProjectionController extends Controller
{
    public function show(Request $request, IncomeCalculator $calculator, IncomeParams $params, IncomeCollectionService $collections): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'months' => ['nullable', 'integer', 'between:1,24'],
            // Cotización manual (ARS por USD): la de Prex casi siempre es algo menor que la oficial, por eso se carga a mano.
            'usd_ars' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'],
        ]);

        $from = $v['from'] ?? date('Y-m');
        $scenario = $calculator->conservative($from, (int) ($v['months'] ?? 12), $params);
        $fee = $collections->observedFeeRate();
        $rate = $v['usd_ars'] ?? null;

        $present = function (IncomeEstimate $e) use ($rate, $fee) {
            $out = [
                'work_month' => $e->workMonth,
                'paid_month' => $e->paidMonth,
                'working_days' => $e->workingDays,
                'coverage' => $e->coverage->value,
                'base' => MoneyPresenter::from($e->base),
                'gratification' => MoneyPresenter::from($e->gratification),
                'commission' => MoneyPresenter::from($e->commission),
                'gross' => MoneyPresenter::from($e->gross),
            ];
            if ($fee['rate'] !== null) {
                $net = new Money((int) round($e->gross->minor * (1 - $fee['rate'])), Currency::USD);
                $out['estimated_net'] = MoneyPresenter::from($net);
            }
            if ($rate !== null) {
                $out['gross_ars'] = MoneyPresenter::from(MoneyPresenter::convert($e->gross, $rate));
            }

            return $out;
        };

        return response()->json(['data' => [
            'params' => [
                'rate_per_day' => MoneyPresenter::from($params->ratePerDay),
                'gratification' => MoneyPresenter::from($params->gratification),
                'commission' => MoneyPresenter::from($params->commission),
            ],
            'months' => array_map($present, $scenario->estimates),
            'conservative' => $scenario->minimum === null ? null : $present($scenario->minimum),
            'skipped_months' => $scenario->skippedMonths,
            'has_provisional' => $scenario->hasProvisional,
            'paypal_fee' => [
                'observed_rate' => $fee['rate'] === null ? null : round($fee['rate'], 4),
                'sample' => $fee['sample'],
                'note' => $fee['sample'] < 3 ? 'Muestra chica: es orientativa. Cargá la comisión real de cada cobro para afinarla.' : null,
            ],
        ]]);
    }
}
