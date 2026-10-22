<?php

namespace App\Services\Fx;

/** Puerto: de dónde sale la cotización oficial. Hoy dolarapi.com; se reemplaza sin tocar el resto. */
interface FxRateFetcher
{
    /**
     * @return array{buy: string, sell: string}  strings decimales con 4 decimales
     *
     * @throws FxUnavailableException
     */
    public function fetch(): array;
}
