<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\Savings\SavingsEntryType;
use App\Http\Controllers\Controller;
use App\Models\SavingsEntry;
use App\Services\Savings\SavingsService;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class SavingsController extends Controller
{
    public function __construct(private readonly SavingsService $savings)
    {
    }

    public function show(): JsonResponse
    {
        $s = $this->savings->summary();
        $ars = fn (?int $m) => $m === null ? null : MoneyPresenter::minor($m, 'ARS');

        return response()->json(['data' => [
            'contributed' => $ars($s->contributed),
            'withdrawn' => $ars($s->withdrawn),
            'current_value' => $ars($s->currentValue),
            'valuation_date' => $s->valuationDate,
            'gain' => $ars($s->gain),
            'gain_pct' => $s->gainPct === null ? null : round($s->gainPct * 100, 2),
            'entries' => array_map(fn (SavingsEntry $e) => [
                'id' => $e->id, 'type' => $e->entry_type->value, 'date' => $e->occurred_on->format('Y-m-d'),
                'amount' => $ars($e->amount_minor), 'note' => $e->note,
            ], $this->savings->entries()),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'type' => ['required', Rule::enum(SavingsEntryType::class)],
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $r = $this->savings->add(
                SavingsEntryType::from($v['type']), $v['date'], Money::fromDecimalString($v['amount'], Currency::ARS)->minor, $v['note'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['id' => $r['entry']->id], 'meta' => ['warnings' => $r['warnings']]], 201);
    }

    public function destroy(SavingsEntry $entry): Response
    {
        $this->savings->remove($entry);

        return response()->noContent();
    }
}
