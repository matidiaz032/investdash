<?php

namespace App\Domain\Money;

/**
 * Moneda en la que se guarda un monto. Cada moneda define su escala (cantidad
 * de decimales) y, con ella, la unidad menor entera en que se persiste:
 * ARS/USD en centavos (2) y USDT con 6 decimales, que es su precisión nativa.
 */
enum Currency: string
{
    case ARS = 'ARS';
    case USD = 'USD';
    case USDT = 'USDT';

    public function scale(): int
    {
        return match ($this) {
            self::ARS, self::USD => 2,
            self::USDT => 6,
        };
    }

    /** Factor de conversión entre unidad mayor y menor (10^scale). */
    public function factor(): int
    {
        return 10 ** $this->scale();
    }
}
