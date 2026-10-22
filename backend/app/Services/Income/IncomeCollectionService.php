<?php

namespace App\Services\Income;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\IncomeCollection;
use App\Models\Transaction;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cobros reales de Kunn: uno por mes trabajado.
 *
 * Dos fuentes de datos con dueños distintos:
 *  - Lo que ENTRÓ (neto, fecha, transacción) viene del ledger importado: lo carga sync().
 *  - Lo que el usuario sabe y el ledger no (total de la factura, comisión real de PayPal) se carga a
 *    mano con record().
 * sync() nunca pisa lo cargado a mano.
 */
final class IncomeCollectionService
{
    /**
     * Crea o actualiza los cobros a partir de las transacciones de ingreso de Kunn. Idempotente.
     *
     * El cobro de septiembre llega a principios de octubre, así que el mes TRABAJADO es el anterior
     * a la fecha de cobro. Si hubiera dos ingresos en el mismo mes de cobro, se suman.
     *
     * @return int cantidad de cobros creados o modificados
     */
    public function syncFromTransactions(): int
    {
        $category = (string) config('investdash.income.source_category');
        $concept = (string) config('investdash.income.source_concept');

        $incomes = Transaction::query()
            ->where('kind', TransactionKind::Income->value)
            ->where('currency', Currency::USD->value)
            ->where('concept_key', $concept)
            ->whereHas('category', fn ($q) => $q->where('name', $category))
            ->orderBy('occurred_on')
            ->get();

        $byWorkMonth = [];
        foreach ($incomes as $t) {
            $work = (new DateTimeImmutable($t->occurred_on->toDateString()))->modify('first day of last month')->format('Y-m');
            $byWorkMonth[$work][] = $t;
        }

        $changed = 0;
        DB::transaction(function () use ($byWorkMonth, &$changed) {
            foreach ($byWorkMonth as $work => $txs) {
                $net = array_sum(array_map(fn ($t) => $t->amount_minor, $txs));
                $last = end($txs);

                $row = IncomeCollection::query()->firstOrNew(['work_month' => $work]);
                $row->fill([
                    'currency' => Currency::USD->value,
                    'received_net_minor' => $net,
                    'received_on' => $last->occurred_on->toDateString(),
                    'transaction_id' => $last->id,
                ]);
                if ($row->isDirty()) {   // idempotencia: sin cambios no se toca
                    $row->save();
                    $changed++;
                }
            }
        });

        return $changed;
    }

    /**
     * Carga lo que solo el usuario sabe. `null` en un campo lo BORRA; para no tocar un campo, no se pasa.
     *
     * @param  array{invoiced_gross?: ?string, paypal_fee?: ?string}  $values  montos como decimal string ("1080.00")
     */
    public function record(string $workMonth, array $values): IncomeCollection
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $workMonth)) {
            throw new InvalidArgumentException("Mes inválido '{$workMonth}' (se espera AAAA-MM).");
        }

        $row = IncomeCollection::query()->firstOrNew(['work_month' => $workMonth]);
        $row->currency = Currency::USD->value;

        foreach (['invoiced_gross' => 'invoiced_gross_minor', 'paypal_fee' => 'paypal_fee_minor'] as $in => $col) {
            if (array_key_exists($in, $values)) {
                $row->{$col} = $values[$in] === null ? null : Money::fromDecimalString((string) $values[$in], Currency::USD)->minor;
            }
        }

        foreach (['invoiced_gross_minor', 'paypal_fee_minor'] as $col) {
            if ($row->{$col} !== null && $row->{$col} < 0) {
                throw new InvalidArgumentException('Los montos no pueden ser negativos.');
            }
        }
        if ($row->invoiced_gross_minor !== null && $row->paypal_fee_minor !== null && $row->paypal_fee_minor > $row->invoiced_gross_minor) {
            throw new InvalidArgumentException('La comisión de PayPal no puede superar el total facturado.');
        }

        $row->save();

        return $row;
    }

    /**
     * Comisión de PayPal observada: (facturado - cobrado) / facturado, sumando todos los cobros que
     * tienen ambos datos. Sirve para estimar el neto futuro; con pocos cobros es solo orientativa.
     *
     * @return array{rate: ?float, sample: int}
     */
    public function observedFeeRate(): array
    {
        $rows = IncomeCollection::query()->whereNotNull('invoiced_gross_minor')->whereNotNull('received_net_minor')->get();
        $gross = (int) $rows->sum('invoiced_gross_minor');
        if ($rows->isEmpty() || $gross <= 0) {
            return ['rate' => null, 'sample' => 0];
        }

        return ['rate' => ($gross - (int) $rows->sum('received_net_minor')) / $gross, 'sample' => $rows->count()];
    }
}
