<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\Classification\KindResolver;
use App\Services\Ledger\TransactionService;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Movimientos del ledger: consulta con filtros y alta / edición / baja manual. */
class TransactionController extends Controller
{
    private const DECIMAL = '/^\d+(\.\d{1,6})?$/';

    public function __construct(private readonly TransactionService $service)
    {
    }

    public function index(Request $request, KindResolver $resolver): JsonResponse
    {
        $v = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'category_id' => ['nullable', 'integer', 'min:0'],            // 0 = sin categoría
            'account_id' => ['nullable', 'integer', 'min:1'],
            'kind' => ['nullable', Rule::in(['expense', 'income'])],
            'currency' => ['nullable', Rule::in(['ARS', 'USD', 'USDT'])],
            'classification' => ['nullable', Rule::in([...array_column(\App\Domain\Classification\ExpenseKind::cases(), 'value'), 'unclassified'])],
            'origin' => ['nullable', Rule::in(['manual', 'imported', 'edited'])],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $rows = Transaction::query()->with(['account:id,name,role', 'category:id,name'])
            ->when($v['month'] ?? null, fn ($q, $m) => $q->whereBetween('occurred_on', ["{$m}-01", date('Y-m-t', strtotime("{$m}-01"))]))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('occurred_on', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('occurred_on', '<=', $d))
            ->when(isset($v['category_id']), fn ($q) => (int) $v['category_id'] === 0 ? $q->whereNull('category_id') : $q->where('category_id', (int) $v['category_id']))
            ->when($v['account_id'] ?? null, fn ($q, $id) => $q->where('account_id', $id))
            ->when($v['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($v['currency'] ?? null, fn ($q, $c) => $q->where('currency', $c))
            ->when($v['origin'] ?? null, fn ($q, $o) => match ($o) {
                'manual' => $q->where('is_manual', true),
                'imported' => $q->where('is_manual', false),
                'edited' => $q->whereNotNull('edited_at'),
            })
            ->when($v['q'] ?? null, fn ($q, $text) => $q->where(fn ($w) => $w->where('description', 'like', "%{$text}%")->orWhere('note', 'like', "%{$text}%")))
            ->orderByDesc('occurred_on')->orderByDesc('id')
            ->get();

        // La clasificación sale de las reglas (concepto > categoría), así que se filtra en memoria, no en SQL.
        $present = $rows->map(fn (Transaction $t) => $this->present($t, $resolver));
        if ($v['classification'] ?? null) {
            $present = $present->where('classification', $v['classification']);
        }
        $present = $present->values();

        $totals = [];
        foreach ($present as $r) {
            $cur = $r['amount']['currency'];
            $totals[$cur][$r['kind']] = ($totals[$cur][$r['kind']] ?? 0) + (int) round((float) $r['amount']['amount'] * (10 ** Currency::from($cur)->scale()));
        }

        $perPage = (int) ($v['per_page'] ?? 50);
        $page = (int) ($v['page'] ?? 1);

        return response()->json([
            'data' => $present->slice(($page - 1) * $perPage, $perPage)->values(),
            'meta' => [
                'total' => $present->count(), 'page' => $page, 'per_page' => $perPage, 'pages' => max(1, (int) ceil($present->count() / $perPage)),
                'totals' => collect($totals)->map(fn ($kinds, $cur) => collect($kinds)->map(fn ($m) => MoneyPresenter::minor($m, $cur))),
            ],
        ]);
    }

    public function store(Request $request, KindResolver $resolver): JsonResponse
    {
        $t = $this->guard(fn () => $this->service->create($this->validated($request, true)));

        return response()->json(['data' => $this->present($t->load(['account:id,name,role', 'category:id,name']), $resolver)], 201);
    }

    public function update(Request $request, Transaction $transaction, KindResolver $resolver): JsonResponse
    {
        $t = $this->guard(fn () => $this->service->update($transaction, $this->validated($request, false)));

        return response()->json(['data' => $this->present($t->load(['account:id,name,role', 'category:id,name']), $resolver)]);
    }

    public function destroy(Transaction $transaction): Response
    {
        $this->guard(fn () => $this->service->delete($transaction));

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'account_id' => [$req, 'integer', Rule::exists('accounts', 'id')],
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'occurred_on' => [$req, 'date_format:Y-m-d'],
            'kind' => [$req, Rule::in(['expense', 'income'])],
            'amount' => [$req, 'regex:' . self::DECIMAL],
            'currency' => [$req, Rule::in(['ARS', 'USD', 'USDT'])],
            'description' => [$req, 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_pending' => ['sometimes', 'boolean'],
        ]);
    }

    /** Los errores de coherencia del dominio salen como 422 con su mensaje. */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function present(Transaction $t, KindResolver $resolver): array
    {
        $cur = Currency::from(trim($t->currency));

        return [
            'id' => $t->id,
            'date' => $t->occurred_on->format('Y-m-d'),
            'kind' => $t->kind->value,
            'amount' => MoneyPresenter::from(new Money($t->amount_minor, $cur)),
            'description' => $t->description,
            'note' => $t->note,
            'category' => $t->category === null ? null : ['id' => $t->category->id, 'name' => $t->category->name],
            'account' => ['id' => $t->account->id, 'name' => $t->account->name, 'role' => $t->account->role?->value],
            // Solo los gastos se clasifican; un ingreso no es fijo ni variable.
            'classification' => $t->kind->value === 'income' ? null : ($resolver->resolve($t->category_id, $t->concept_key)?->value ?? 'unclassified'),
            'pending' => (bool) $t->is_pending,
            'manual' => (bool) $t->is_manual,
            'edited' => $t->edited_at !== null,
        ];
    }
}
