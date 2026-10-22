<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calendar\Month;
use App\Http\Controllers\Controller;
use App\Services\Availability\AvailabilityService;
use App\Services\Fx\FxRateService;
use App\Services\Fx\FxUnavailableException;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AvailabilityController extends Controller
{
    public function show(Request $request, AvailabilityService $service): JsonResponse
    {
        $v = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'usd_ars' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'],
            // previous = el mes anterior; average = promedio de los últimos 3 meses con datos.
            'basis' => ['nullable', 'in:previous,average'],
        ]);

        try {
            $r = $service->forMonth($v['month'] ?? Month::current(), $v['usd_ars'] ?? null, null, $this->basis($v['basis'] ?? null));
        } catch (FxUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $ars = fn (int $minor) => MoneyPresenter::minor($minor, 'ARS');
        $a = $r['availability'];

        return response()->json(['data' => [
            'month' => $r['month'],
            'basis' => $r['basis'] === AvailabilityService::BASIS_PREVIOUS ? 'previous' : 'average',
            'basis_months' => $r['history']['months_used'],
            // libre = ingreso − aporte − comprometido − tarjetas − esencial
            'available' => $ars($a->available),
            'deficit' => $a->deficit,
            'breakdown' => [
                'income' => $ars($a->income),
                'fund_contribution' => ['pct' => $r['fund']['pct'], 'amount' => $ars($a->fundContribution)],
                'committed' => $ars($a->committed),
                'cards' => [
                    'total' => $ars($r['cards']['total_minor']),
                    'by_issuer' => collect($r['cards']['by_issuer'])->map(fn ($c) => ['label' => $c['label'], 'source' => $c['source'], 'amount' => $ars($c['amount_minor'])])->all(),
                    'unassigned' => $ars($r['cards']['other_minor']),
                ],
                'essential' => $ars($a->essential),
            ],
            // Referencia, no descuento: se pagan con el libre y son lo primero que se recorta.
            'references' => [
                'occasional' => $ars($a->occasional),
                'discretionary' => $ars($a->discretionary),
                'left_normal' => $ars($a->leftNormal),
            ],
            'options' => array_map(fn ($o) => ['key' => $o['key'], 'label' => $o['label'], 'extra_to_fund' => $ars($o['extra_to_fund']), 'extra_to_savings' => $ars($o['extra_to_savings']), 'free' => $ars($o['free'])], $a->options),
            'fund' => [
                'current' => $ars($r['fund']['current_minor']),
                'target' => $ars($r['fund']['target_minor']),
                'gap' => $ars($a->fundGap),
                'months_to_target_at_minimum' => $a->monthsToTargetAtMinimum,
            ],
            'sources' => [
                'income' => [
                    'work_month' => $r['income']['work_month'],
                    'source' => $r['income']['source'],
                    'usd' => $r['income']['usd_minor'] === null ? null : MoneyPresenter::minor($r['income']['usd_minor'], 'USD'),
                    'paypal_fee_rate' => $r['income']['fee_rate'] === null ? null : round($r['income']['fee_rate'], 4),
                ],
                'fx' => ['buy' => $r['fx']->buy, 'source' => $r['fx']->source, 'date' => $r['fx']->date],
                'income_fx' => $r['income']['fx'],
                'spending_months' => $r['history']['months_used'],
                'spending_fx' => $r['history']['fx'],
            ],
            'alerts' => $r['alerts'],
            'seasonal' => $r['history']['seasonal'] === null ? null : [
                'concepts' => $r['history']['seasonal']['concepts'],
                'basis' => $r['history']['seasonal']['basis'],
                'average' => $ars($r['history']['seasonal']['average_minor']),
                'estimate' => $ars($r['history']['seasonal']['estimate_minor']),
            ],
            'warnings' => $r['warnings'],
        ]]);
    }

    public function history(Request $request, AvailabilityService $service): JsonResponse
    {
        $v = $request->validate([
            'months' => ['nullable', 'integer', 'between:1,24'],
            'usd_ars' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'],
            'basis' => ['nullable', 'in:previous,average'],
        ]);

        try {
            $rows = $service->history((int) ($v['months'] ?? 6), $v['usd_ars'] ?? null, null, $this->basis($v['basis'] ?? null));
        } catch (FxUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $ars = fn (?int $m) => $m === null ? null : MoneyPresenter::minor($m, 'ARS');

        return response()->json(['data' => array_map(fn ($r) => [
            'month' => $r['month'],
            'partial' => $r['partial'],
            'income' => $ars($r['income']),
            'fund_contribution' => $ars($r['fund_contribution']),
            'available' => $ars($r['available']),
            'actual' => collect($r['actual'])->map(fn ($m) => $ars($m))->all(),
            'actual_total' => $ars($r['actual_total']),
            'real_left' => $ars($r['real_left']),
        ], $rows)]);
    }

    private function basis(?string $name): int
    {
        return $name === 'previous' ? AvailabilityService::BASIS_PREVIOUS : AvailabilityService::BASIS_AVERAGE;
    }

    public function fx(FxRateService $fx): JsonResponse
    {
        try {
            $q = $fx->current();
        } catch (FxUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['buy' => $q->buy, 'sell' => $q->sell, 'source' => $q->source, 'date' => $q->date]]);
    }

    public function setFx(Request $request, FxRateService $fx): JsonResponse
    {
        $v = $request->validate(['rate' => ['required', 'regex:/^\d+(\.\d{1,4})?$/']]);
        $r = $fx->setManual($v['rate']);

        return response()->json(['data' => ['buy' => $r->buy, 'sell' => $r->sell, 'source' => 'manual', 'date' => $r->rate_date->format('Y-m-d')]]);
    }

    /** Quita la cotización manual de HOY: vuelve a mandar la oficial (o la manual anterior más reciente). */
    public function clearFx(FxRateService $fx): Response
    {
        return $fx->clearManualToday() ? response()->noContent() : response()->noContent(404);
    }

    public function refreshFx(FxRateService $fx): JsonResponse
    {
        try {
            $r = $fx->refreshOfficial();
        } catch (FxUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['data' => ['buy' => $r->buy, 'sell' => $r->sell, 'source' => 'official', 'date' => $r->rate_date->format('Y-m-d')]]);
    }
}
