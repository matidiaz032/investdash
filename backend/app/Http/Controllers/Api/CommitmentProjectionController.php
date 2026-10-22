<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calendar\Month;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Models\Commitment;
use App\Services\Commitments\CommitmentProjector;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommitmentProjectionController extends Controller
{
    public function show(Request $request, CommitmentProjector $projector): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'months' => ['nullable', 'integer', 'between:1,60'],
        ]);

        $p = $projector->project(Commitment::query()->get(), $v['from'] ?? Month::current(), (int) ($v['months'] ?? 12));
        $m = fn (int $minor, string $cur) => MoneyPresenter::from(new Money($minor, Currency::from($cur)));

        return response()->json(['data' => [
            'from' => $p->from,
            'months' => $p->horizon,
            'by_currency' => collect($p->months)->map(fn ($rows, $cur) => collect($rows)->map(fn ($r) => [
                'month' => $r['month'],
                'total' => $m($r['total_minor'], $cur),
                'count' => $r['count'],
                'installments' => collect($r['installments'])->map(fn ($i) => [
                    'id' => $i['id'], 'name' => $i['name'], 'number' => $i['number'], 'of' => $i['of'], 'amount' => $m($i['amount_minor'], $cur),
                ])->values(),
            ])->values()),
            // Qué termina y cuánta plata libera, en orden de fecha: es la respuesta a "¿cuándo respiro?".
            'releases' => collect($p->releases)->map(fn ($rows, $cur) => collect($rows)->map(fn ($r) => [
                'id' => $r['id'],
                'name' => $r['name'],
                'last_installment_month' => $r['last_installment_month'],
                'free_from_month' => $r['free_from_month'],
                'freed' => $m($r['freed_minor'], $cur),
            ])->values()),
        ]]);
    }
}
