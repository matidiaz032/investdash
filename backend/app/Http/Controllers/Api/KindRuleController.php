<?php

namespace App\Http\Controllers\Api;

use App\Domain\Classification\ExpenseKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpsertKindRuleRequest;
use App\Models\Category;
use App\Models\KindRule;
use App\Services\Classification\KindRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use InvalidArgumentException;

class KindRuleController extends Controller
{
    // El service entra por inyección de dependencias: el contenedor lo construye y lo pasa.
    public function __construct(private readonly KindRuleService $rules)
    {
    }

    public function upsert(UpsertKindRuleRequest $request): JsonResponse
    {
        $category = Category::query()->findOrFail($request->validated('category_id'));
        $rule = $this->rules->set($category, ExpenseKind::from($request->validated('kind')), $request->validated('concept'));
        $created = $rule->wasRecentlyCreated;
        if ($request->has('seasonal')) {
            try {
                $rule = $this->rules->setSeasonal($category, $request->validated('concept'), (bool) $request->validated('seasonal'));
            } catch (InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }
        }

        return response()->json(['data' => [
            'id' => $rule->id,
            'category_id' => $rule->category_id,
            'concept_key' => $rule->concept_key,
            'kind' => $rule->kind->value,
            'seasonal' => (bool) $rule->seasonal,
        ]], $created ? 201 : 200);
    }

    public function destroy(KindRule $kindRule): Response
    {
        $kindRule->delete();

        return response()->noContent();
    }
}
