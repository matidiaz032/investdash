<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateIncomeCollectionRequest;
use App\Models\IncomeCollection;
use App\Services\Income\IncomeCalculator;
use App\Services\Income\IncomeCollectionService;
use App\Services\Income\IncomeParams;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class IncomeCollectionController extends Controller
{
    public function __construct(
        private readonly IncomeCollectionService $service,
        private readonly IncomeCalculator $calculator,
        private readonly IncomeParams $params,
    ) {
    }

    public function index(): JsonResponse
    {
        $rows = IncomeCollection::query()->orderByDesc('work_month')->get();

        return response()->json(['data' => $rows->map(fn ($r) => $this->present($r))->values()]);
    }

    public function update(UpdateIncomeCollectionRequest $request, string $workMonth): JsonResponse
    {
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $workMonth) === 1, 404);

        try {
            $row = $this->service->record($workMonth, $request->validated());
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->present($row)]);
    }

    private function present(IncomeCollection $r): array
    {
        $expected = $this->calculator->forWorkMonth($r->work_month, $this->params);
        $money = fn (?int $minor) => $minor === null ? null : MoneyPresenter::minor($minor, $r->currency);

        return [
            'work_month' => $r->work_month,
            'received_on' => $r->received_on?->toDateString(),
            'invoiced_gross' => $money($r->invoiced_gross_minor),
            'paypal_fee' => $money($r->paypal_fee_minor),
            'received_net' => $money($r->received_net_minor),
            // Lo que la fórmula y el calendario dicen que se tendría que haber facturado (null si falta el calendario).
            'expected_gross' => $expected->coverage->value === 'missing' ? null : MoneyPresenter::from($expected->gross),
            'working_days' => $expected->coverage->value === 'missing' ? null : $expected->workingDays,
            'implied_fee' => $money($r->impliedFeeMinor()),
            'implied_fee_rate' => $r->impliedFeeRate() === null ? null : round($r->impliedFeeRate(), 4),
            'reconciliation' => $r->reconciliation(),
        ];
    }
}
