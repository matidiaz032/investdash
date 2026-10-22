<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\FundStateRequest;
use App\Services\Fund\FundRevisionConflict;
use App\Services\Fund\FundStateService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/** Estado del fondo de emergencia (reemplaza a server/storePlugin.js). Ver FundStateService para el contrato. */
class FundStateController extends Controller
{
    public function __construct(private readonly FundStateService $fund)
    {
    }

    public function show(): JsonResponse
    {
        if (! $this->fund->exists()) {
            return response()->json(['message' => 'No hay datos del fondo en el backend. Corré "php artisan fund:import-legacy".'], 404);
        }

        return response()->json(['data' => $this->fund->read()]);
    }

    public function update(FundStateRequest $request): JsonResponse
    {
        try {
            $saved = $this->fund->write($request->validated('state'), (int) $request->validated('rev'));
        } catch (FundRevisionConflict) {
            // 409 con el estado vigente: el cliente lo adopta y el usuario repite su último cambio.
            return response()->json(['message' => 'El fondo se actualizó desde otra pestaña.', 'data' => $this->fund->read()], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $saved]);
    }
}
