<?php

namespace App\Services\Budge;

use App\Domain\Budge\BudgeAccount;
use App\Domain\Budge\BudgeGoal;
use App\Models\Account;
use App\Models\AccountSnapshot;
use App\Models\GoalSnapshot;

/**
 * Guarda, para un lote, la foto de saldos por cuenta y de metas. Además mantiene el
 * catálogo de cuentas (moneda y si es de ahorro), incluyendo cuentas sin movimientos.
 */
final class SnapshotRecorder
{
    /**
     * @param  list<BudgeAccount>  $accounts
     * @param  list<BudgeGoal>  $goals
     * @return array{0: int, 1: int} cuentas y metas registradas
     */
    public function record(int $batchId, array $accounts, array $goals): array
    {
        foreach ($accounts as $a) {
            $account = Account::query()->firstOrCreate(['name' => $a->name]);
            $account->fill(['currency' => $a->currency->value, 'is_savings' => $a->isSavings]);
            if ($account->isDirty()) {
                $account->save();
            }

            AccountSnapshot::query()->create([
                'import_batch_id' => $batchId,
                'account_id' => $account->id,
                'currency' => $a->currency->value,
                'balance_minor' => $a->balance->minor,
                'available_minor' => $a->available->minor,
                'credit_limit_minor' => $a->creditLimit->minor,
            ]);
        }

        foreach ($goals as $g) {
            GoalSnapshot::query()->create([
                'import_batch_id' => $batchId,
                'name' => $g->name,
                'required_minor' => $g->required->minor,
                'required_currency' => $g->required->currency->value,
                'accumulated_minor' => $g->accumulated->minor,
                'accumulated_currency' => $g->accumulated->currency->value,
                'planned_on' => $g->plannedOn,
                'category' => $g->category,
                'description' => $g->description,
            ]);
        }

        return [count($accounts), count($goals)];
    }
}
