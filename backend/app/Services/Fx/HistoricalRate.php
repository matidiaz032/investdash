<?php

namespace App\Services\Fx;

/** Cotización USD→ARS que realmente se aplicó (sacada de las conversiones de Budge) y qué tan cerca cae de la fecha pedida. */
final readonly class HistoricalRate
{
    public function __construct(
        public string $rate,           // ARS por USD, "1518.0000"
        public string $observedOn,     // fecha de la conversión (o "AAAA-MM" si es promedio del mes)
        public int $gapDays,           // distancia a la fecha pedida; 0 = el mismo día / dentro del mes
        public int $samples,           // cuántas conversiones respaldan el número
    ) {
    }

    public function asQuote(): FxQuote
    {
        return new FxQuote($this->rate, $this->rate, 'budge', $this->observedOn);
    }
}
