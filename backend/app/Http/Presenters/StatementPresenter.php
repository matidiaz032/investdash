<?php

namespace App\Http\Presenters;

use App\Models\CardStatement;
use App\Models\CardStatementLine;
use App\Models\CardStatementPayment;
use App\Support\MoneyPresenter;

final class StatementPresenter
{
    /** @return array<string, mixed> */
    public static function summary(CardStatement $s): array
    {
        $s->loadMissing('payments.transaction.account');

        return [
            'id' => $s->id,
            'issuer' => $s->issuer->value,
            'issuer_label' => $s->issuer->label(),
            'closing_on' => $s->closing_on->toDateString(),
            'due_on' => $s->due_on->toDateString(),
            'status' => $s->status,
            'checks_ok' => $s->checks_ok,
            'balance' => array_filter([
                'ARS' => MoneyPresenter::minor((int) $s->balance_ars_minor, 'ARS'),
                'USD' => $s->balance_usd_minor ? MoneyPresenter::minor((int) $s->balance_usd_minor, 'USD') : null,
            ]),
            'minimum_payment' => $s->minimum_ars_minor === null ? null : MoneyPresenter::minor((int) $s->minimum_ars_minor, 'ARS'),
            'source_name' => $s->source_name,
            'parsed_at' => $s->parsed_at->toIso8601String(),
            'confirmed_at' => $s->confirmed_at?->toIso8601String(),
            'warnings' => $s->warnings ?? [],
            'failed_checks' => collect($s->checks)->where('ok', false)->map(fn ($c) => self::check($c))->values(),
            'payments' => $s->payments->map(fn (CardStatementPayment $p) => [
                'currency' => trim($p->currency),
                'expected' => MoneyPresenter::minor((int) $p->expected_minor, $p->currency),
                'status' => $p->status,
                'difference' => $p->difference_minor === null ? null : MoneyPresenter::minor((int) $p->difference_minor, $p->currency),
                'transaction' => $p->transaction === null ? null : self::transaction($p->transaction),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(CardStatement $s): array
    {
        $s->loadMissing('lines.matchedTransaction.account');

        return self::summary($s) + [
            'checks' => collect($s->checks)->map(fn ($c) => self::check($c))->values(),
            'future_installments' => collect($s->future_installments ?? [])->map(fn ($minor) => MoneyPresenter::minor((int) $minor, 'ARS')),
            'lines' => $s->lines->map(fn (CardStatementLine $l) => [
                'occurred_on' => $l->occurred_on?->toDateString(),
                'kind' => $l->kind->value,
                'description' => $l->description,
                'amount' => MoneyPresenter::minor((int) $l->amount_minor, $l->currency),
                'installment' => $l->installment_total ? ['number' => $l->installment_number, 'of' => $l->installment_total] : null,
                'reference' => $l->reference,
                'ledger_transaction' => $l->matchedTransaction === null ? null : self::transaction($l->matchedTransaction),
            ])->values(),
        ];
    }

    /** @param  array<string, mixed>  $c */
    private static function check(array $c): array
    {
        return [
            'name' => $c['name'],
            'ok' => $c['ok'],
            'expected' => MoneyPresenter::minor((int) $c['expected_minor'], $c['currency']),
            'actual' => MoneyPresenter::minor((int) $c['actual_minor'], $c['currency']),
        ];
    }

    /** @return array<string, mixed> */
    public static function transaction($t): array
    {
        return [
            'id' => $t->id,
            'date' => $t->occurred_on->toDateString(),
            'description' => $t->description,
            'account' => $t->account?->name,
            'amount' => MoneyPresenter::minor((int) $t->amount_minor, $t->currency),
        ];
    }
}
