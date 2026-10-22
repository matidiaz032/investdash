<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calendar\Month;
use App\Http\Controllers\Controller;
use App\Http\Presenters\CommitmentPresenter;
use App\Http\Requests\CommitmentRequest;
use App\Models\Commitment;
use App\Services\Commitments\CommitmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

class CommitmentController extends Controller
{
    public function __construct(private readonly CommitmentService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'as_of' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'include_current' => ['nullable', 'boolean'],
            'state' => ['nullable', 'in:upcoming,active,finished'],
        ]);
        $asOf = $v['as_of'] ?? Month::current();
        $includeCurrent = (bool) ($v['include_current'] ?? true);

        $items = Commitment::query()->with('account:id,name')->orderBy('name')->get()
            ->map(fn (Commitment $c) => CommitmentPresenter::present($c, $asOf, $includeCurrent))
            ->when($v['state'] ?? null, fn ($rows, $state) => $rows->where('state', $state))
            ->sortBy([['end_month', 'asc'], ['name', 'asc']])
            ->values();

        return response()->json(['data' => $items, 'meta' => ['as_of' => $asOf, 'count' => $items->count()]]);
    }

    public function store(CommitmentRequest $request): JsonResponse
    {
        $c = $this->guard(fn () => $this->service->create($request->validated()));

        return response()->json(['data' => CommitmentPresenter::present($c->load('account:id,name'), Month::current())], 201);
    }

    public function update(CommitmentRequest $request, Commitment $commitment): JsonResponse
    {
        $c = $this->guard(fn () => $this->service->update($commitment, $request->validated()));

        return response()->json(['data' => CommitmentPresenter::present($c->load('account:id,name'), Month::current())]);
    }

    public function destroy(Commitment $commitment): Response
    {
        $commitment->delete();

        return response()->noContent();
    }

    /** Los errores de coherencia del dominio salen como 422 con su mensaje, no como 500. */
    private function guard(callable $fn): Commitment
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }
}
