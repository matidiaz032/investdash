<?php

namespace App\Domain\Budge;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;

/**
 * Una conversión real entre monedas que Budge registró como transferencia entre dos cuentas
 * (por ejemplo PayPal en USD → Prex en ARS). La cotización que se aplicó es la que salta de los dos montos.
 */
final readonly class FxConversion
{
    public const SELL_USD = 'sell_usd';   // salieron dólares y entraron pesos (vendiste USD)
    public const BUY_USD = 'buy_usd';     // salieron pesos y entraron dólares (compraste USD)

    public function __construct(
        public string $date,             // Y-m-d
        public string $fromAccount,
        public string $toAccount,
        public Money $from,              // lo que salió (positivo)
        public Money $to,                // lo que entró (positivo)
    ) {
    }

    public function direction(): string
    {
        return $this->from->currency === Currency::ARS ? self::BUY_USD : self::SELL_USD;
    }

    /** ARS por USD, con 4 decimales ("1495.0000"). USDT se toma 1:1 con USD. */
    public function rate(): string
    {
        [$ars, $usd] = $this->from->currency === Currency::ARS ? [$this->from, $this->to] : [$this->to, $this->from];

        return number_format(($ars->minor / $ars->currency->factor()) / ($usd->minor / $usd->currency->factor()), 4, '.', '');
    }

    public function fingerprint(): string
    {
        return hash('sha256', implode('|', [$this->date, $this->fromAccount, $this->toAccount, $this->from->currency->value, $this->from->minor, $this->to->currency->value, $this->to->minor]));
    }
}
