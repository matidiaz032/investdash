<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\Ledger\CategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class CategoryController extends Controller
{
    public function __construct(private readonly CategoryService $categories)
    {
    }

    public function index(): JsonResponse
    {
        $categories = Category::query()->with('kindRules')->withCount('transactions')->orderBy('name')->get();

        return response()->json(['data' => $categories->map(fn (Category $c) => $this->present($c))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate(['name' => ['required', 'string', 'max:80']]);

        return response()->json(['data' => $this->present($this->guard(fn () => $this->categories->create($v['name']))->loadCount('transactions')->load('kindRules'))], 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $v = $request->validate(['name' => ['required', 'string', 'max:80']]);

        return response()->json(['data' => $this->present($this->guard(fn () => $this->categories->rename($category, $v['name']))->loadCount('transactions')->load('kindRules'))]);
    }

    public function destroy(Category $category): Response
    {
        $this->guard(fn () => $this->categories->delete($category));

        return response()->noContent();
    }

    /** Pasa todos los movimientos de esta categoría a otra y la borra. */
    public function merge(Request $request, Category $category): JsonResponse
    {
        $v = $request->validate(['into_id' => ['required', 'integer', Rule::exists('categories', 'id')]]);
        $moved = $this->guard(fn () => $this->categories->merge($category, Category::query()->findOrFail($v['into_id'])));

        return response()->json(['data' => ['moved' => $moved, 'into_id' => (int) $v['into_id']]]);
    }

    /** @return array<string, mixed> */
    private function present(Category $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'transactions' => $c->transactions_count,
            'default_kind' => $c->kindRules->firstWhere('concept_key', '')?->kind->value,
            'default_rule_id' => $c->kindRules->firstWhere('concept_key', '')?->id,
            'concept_rules' => $c->kindRules->where('concept_key', '!=', '')->map(fn ($r) => [
                'id' => $r->id,
                'concept_key' => $r->concept_key,
                'kind' => $r->kind->value,
                'seasonal' => (bool) $r->seasonal,
            ])->values(),
        ];
    }

    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }
}
