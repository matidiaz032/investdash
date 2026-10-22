<?php

namespace App\Domain\Commitments;

use App\Domain\Calendar\Month;
use App\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Plan de cuotas: todo lo que se puede deducir de "la cuota N se cobró en el mes M".
 *
 * Se modela con un ANCLA (número de cuota + mes en que se cobró) y no con la fecha de compra,
 * porque eso es lo que dicen los resúmenes ("cuota 10/12" en el vencimiento de agosto) y lo que
 * después se puede contrastar con los pagos reales. El mes es el de VENCIMIENTO, o sea cuando la
 * plata sale de la cuenta, no el mes en que se hizo la compra ni el del cierre.
 *
 * Lógica pura: sin base de datos, sin "hoy". Todo lo que depende de una fecha de referencia la
 * recibe como parámetro, para que sea determinista y testeable.
 *
 * Convención sobre "pagadas": una cuota cuyo mes es ANTERIOR a la referencia está pagada; la del
 * mes de referencia es la "actual" (vence ese mes) y recién las posteriores son futuras.
 */
final readonly class InstallmentPlan
{
    /**
     * @param  string|null  $cancelledFrom  desde este mes (inclusive) ya no se cobra más (cancelación o pago anticipado)
     */
    public function __construct(
        public Money $installment,
        public int $total,
        public int $anchorNumber,
        public string $anchorMonth,
        public ?string $cancelledFrom = null,
    ) {
        if ($installment->minor <= 0) {
            throw new InvalidArgumentException('El monto de la cuota debe ser positivo.');
        }
        if ($total < 1) {
            throw new InvalidArgumentException('El plan necesita al menos una cuota.');
        }
        if ($anchorNumber < 1 || $anchorNumber > $total) {
            throw new InvalidArgumentException("La cuota {$anchorNumber} no existe en un plan de {$total}.");
        }
        Month::assertValid($anchorMonth, 'Mes de la cuota');
        if ($cancelledFrom !== null) {
            Month::assertValid($cancelledFrom, 'Mes de cancelación');
            // La cuota del ancla es un hecho (ya se cobró en ese mes): no se puede cancelar "hacia atrás" de ella.
            if ($this->lastNumber() < $anchorNumber) {
                throw new InvalidArgumentException("No se puede cancelar desde {$cancelledFrom}: la cuota {$anchorNumber} ya figura cobrada en {$anchorMonth}.");
            }
        }
    }

    public function monthOf(int $number): string
    {
        return Month::add($this->anchorMonth, $number - $this->anchorNumber);
    }

    /** Última cuota que efectivamente se cobra (menor que el total si se canceló antes). */
    public function lastNumber(): int
    {
        if ($this->cancelledFrom === null) {
            return $this->total;
        }

        // Cuotas cuyo mes es anterior al de cancelación.
        $lastBefore = $this->anchorNumber + Month::diff($this->anchorMonth, $this->cancelledFrom) - 1;

        return min($this->total, $lastBefore);
    }

    public function isCancelledEarly(): bool
    {
        return $this->lastNumber() < $this->total;
    }

    public function startMonth(): string
    {
        return $this->monthOf(1);
    }

    public function endMonth(): string
    {
        return $this->monthOf($this->lastNumber());
    }

    /** Mes desde el cual ese compromiso deja de pesar en el presupuesto. */
    public function freeFromMonth(): string
    {
        return Month::add($this->endMonth(), 1);
    }

    /** Número de cuota que vence en $month, o null si en ese mes no hay cuota. */
    public function numberAt(string $month): ?int
    {
        $n = $this->anchorNumber + Month::diff($this->anchorMonth, $month);

        return ($n >= 1 && $n <= $this->lastNumber()) ? $n : null;
    }

    /** @return list<Installment> */
    public function installments(): array
    {
        $out = [];
        for ($n = 1; $n <= $this->lastNumber(); $n++) {
            $out[] = new Installment($n, $this->monthOf($n), $this->installment);
        }

        return $out;
    }

    /** Cuotas ya pagadas a la fecha de referencia: las de meses anteriores. */
    public function paidAsOf(string $reference): int
    {
        Month::assertValid($reference, 'Mes de referencia');

        return max(0, min($this->lastNumber(), $this->anchorNumber + Month::diff($this->anchorMonth, $reference) - 1));
    }

    /** ¿Vence una cuota justo en el mes de referencia? */
    public function dueIn(string $reference): bool
    {
        return $this->numberAt($reference) !== null;
    }

    /**
     * Cuotas que faltan. Con $includeCurrent (por defecto) cuenta la que vence en el mes de referencia:
     * "lo que me falta pagar" incluye lo de este mes mientras no sepamos que ya se pagó.
     */
    public function remainingAsOf(string $reference, bool $includeCurrent = true): int
    {
        $paid = $this->paidAsOf($reference);
        $remaining = $this->lastNumber() - $paid;
        if (! $includeCurrent && $this->dueIn($reference)) {
            $remaining--;
        }

        return max(0, $remaining);
    }

    public function remainingTotalAsOf(string $reference, bool $includeCurrent = true): Money
    {
        return new Money($this->installment->minor * $this->remainingAsOf($reference, $includeCurrent), $this->installment->currency);
    }

    /** Total que se termina pagando con este plan (con la cancelación aplicada). */
    public function totalCost(): Money
    {
        return new Money($this->installment->minor * $this->lastNumber(), $this->installment->currency);
    }

    /** Estado respecto de la referencia: upcoming | active | finished. */
    public function stateAsOf(string $reference): string
    {
        Month::assertValid($reference, 'Mes de referencia');

        return match (true) {
            Month::diff($reference, $this->startMonth()) > 0 => 'upcoming',
            Month::diff($reference, $this->endMonth()) < 0 => 'finished',
            default => 'active',
        };
    }
}
