<?php

namespace App\Http\Controllers\Api;

use App\Domain\Classification\ExpenseKind;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Los 5 niveles de gasto con su significado y ejemplos: una sola fuente para que la app los recuerde siempre igual. */
class ExpenseLevelController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (ExpenseKind $k) => [
            'key' => $k->value,
            'label' => $k->label(),
            'description' => $k->description(),
            'examples' => $k->examples(),
            'counts_as_spending' => $k->isSpending(),
        ], ExpenseKind::cases())]);
    }
}
