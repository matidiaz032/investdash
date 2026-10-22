<?php

namespace App\Http\Presenters;

use App\Models\Commitment;
use App\Support\MoneyPresenter;

/** Cómo sale un compromiso por la API (y por consola): datos guardados + lo que se deduce a una fecha de referencia. */
final class CommitmentPresenter
{
    /** @return array<string, mixed> */
    public static function present(Commitment $c, string $asOf, bool $includeCurrent = true): array
    {
        $plan = $c->plan();

        return [
            'id' => $c->id,
            'name' => $c->name,
            'kind' => $c->kind->value,
            'account' => $c->account === null ? null : ['id' => $c->account->id, 'name' => $c->account->name],
            'installment' => MoneyPresenter::from($plan->installment),
            'total_installments' => $plan->total,
            'anchor' => ['installment_number' => $plan->anchorNumber, 'month' => $plan->anchorMonth],
            'cancelled_from' => $c->cancelled_from,
            'notes' => $c->notes,
            'external_ref' => $c->external_ref,
            // --- deducido
            'start_month' => $plan->startMonth(),
            'end_month' => $plan->endMonth(),
            'cancelled_early' => $plan->isCancelledEarly(),
            'total_cost' => MoneyPresenter::from($plan->totalCost()),
            'as_of' => $asOf,
            'state' => $plan->stateAsOf($asOf),
            'due_this_month' => $plan->dueIn($asOf),
            'current_installment' => $plan->numberAt($asOf),
            'paid' => $plan->paidAsOf($asOf),
            'remaining' => $plan->remainingAsOf($asOf, $includeCurrent),
            'remaining_total' => MoneyPresenter::from($plan->remainingTotalAsOf($asOf, $includeCurrent)),
            'frees_from' => $plan->freeFromMonth(),
            'frees' => MoneyPresenter::from($plan->installment),
        ];
    }
}
