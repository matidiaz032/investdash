<?php

namespace App\Http\Controllers\Api;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAccountRequest;
use App\Models\Account;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function index(): JsonResponse
    {
        $accounts = Account::query()
            ->with(['snapshots.batch:id,exported_on'])
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $accounts->map(fn (Account $a) => $this->present($a))->values()]);
    }

    /** Alta de una cuenta/billetera (por ejemplo para cargar movimientos a mano en una que todavía no existe). */
    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('accounts', 'name')],
            'currency' => ['nullable', Rule::in(['ARS', 'USD', 'USDT'])],
            'role' => ['nullable', Rule::enum(\App\Domain\Classification\WalletRole::class)],
        ]);
        $a = Account::query()->create(['name' => trim($v['name']), 'currency' => $v['currency'] ?? null, 'role' => $v['role'] ?? null]);

        return response()->json(['data' => $this->present($a->load('snapshots.batch:id,exported_on'))], 201);
    }

    public function rename(Request $request, Account $account): JsonResponse
    {
        $v = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('accounts', 'name')->ignore($account->id)]]);
        $account->update(['name' => trim($v['name'])]);

        return response()->json(['data' => $this->present($account->load('snapshots.batch:id,exported_on'))]);
    }

    public function update(UpdateAccountRequest $request, Account $account): JsonResponse
    {
        $account->update(['role' => $request->validated('role')]);

        return response()->json(['data' => $this->present($account->load('snapshots.batch:id,exported_on'))]);
    }

    private function present(Account $a): array
    {
        // Saldo de la exportación más reciente.
        $latest = $a->snapshots
            ->sortByDesc(fn ($s) => $s->batch->exported_on->toDateString() . sprintf('%012d', $s->id))
            ->first();

        return [
            'id' => $a->id,
            'name' => $a->name,
            'currency' => $a->currency === null ? null : trim($a->currency),
            'is_savings' => $a->is_savings,
            'role' => $a->role?->value,
            'latest_balance' => $latest === null ? null : [
                'amount' => (new Money($latest->balance_minor, Currency::from(trim($latest->currency))))->toDecimalString(),
                'currency' => trim($latest->currency),
                'as_of' => $latest->batch->exported_on->toDateString(),
            ],
        ];
    }
}
