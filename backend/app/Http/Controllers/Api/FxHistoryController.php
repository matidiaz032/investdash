<?php

namespace App\Http\Controllers\Api;

use App\Domain\Budge\FxConversion as Conv;
use App\Http\Controllers\Controller;
use App\Models\FxConversion;
use App\Services\Fx\HistoricalFxService;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Conversiones USD↔ARS reales (de Budge) y la cotización promedio de venta de cada mes. */
class FxHistoryController extends Controller
{
    public function conversions(Request $request, HistoricalFxService $historical): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $rows = FxConversion::query()
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('occurred_on', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('occurred_on', '<=', $d))
            ->orderByDesc('occurred_on')->orderByDesc('id')->get();

        $monthly = [];
        foreach ($rows->where('direction', Conv::SELL_USD)->groupBy(fn ($r) => $r->occurred_on->format('Y-m'))->keys() as $month) {
            $m = $historical->rateForMonth($month);
            $monthly[$month] = ['sell_rate' => $m?->rate, 'conversions' => $m?->samples];
        }
        ksort($monthly);

        return response()->json(['data' => [
            'conversions' => $rows->map(fn (FxConversion $r) => [
                'id' => $r->id,
                'date' => $r->occurred_on->format('Y-m-d'),
                'direction' => $r->direction,
                'from_account' => $r->from_account,
                'to_account' => $r->to_account,
                'from' => MoneyPresenter::minor($r->from_minor, $r->from_currency),
                'to' => MoneyPresenter::minor($r->to_minor, $r->to_currency),
                'rate' => $r->rate,
            ])->values(),
            'monthly' => $monthly,
        ]]);
    }
}
