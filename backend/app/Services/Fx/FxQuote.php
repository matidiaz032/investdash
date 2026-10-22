<?php

namespace App\Services\Fx;

/** Cotización USD→ARS en uso. `buy`/`sell` son strings decimales (hasta 4 decimales): nunca float. */
final readonly class FxQuote
{
    public function __construct(
        public string $buy,
        public string $sell,
        public string $source,      // official | manual | override
        public string $date,        // AAAA-MM-DD
    ) {
    }
}
