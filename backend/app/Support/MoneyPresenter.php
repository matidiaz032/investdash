<?php

namespace App\Support;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;

/** Cómo sale un monto por la API: siempre decimal string + moneda, nunca un float. */
final class MoneyPresenter
{
    /** @return array{amount: string, currency: string} */
    public static function from(Money $m): array
    {
        return ['amount' => $m->toDecimalString(), 'currency' => $m->currency->value];
    }

    /** @return array{amount: string, currency: string} */
    public static function minor(int $minor, string $currency): array
    {
        return self::from(new Money($minor, Currency::from(trim($currency))));
    }

    /**
     * Convierte un monto USD a ARS con una cotización manual (ARS por USD, hasta 4 decimales).
     * Aritmética entera: ARS en centavos = USD en centavos × cotización.
     */
    public static function convert(Money $usd, string $rate): Money
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,4}))?$/', $rate, $m)) {
            throw new \InvalidArgumentException("Cotización inválida '{$rate}'.");
        }
        $scaled = (int) ($m[1] . str_pad($m[2] ?? '', 4, '0'));   // cotización × 10.000

        return new Money((int) round($usd->minor * $scaled / 10000), Currency::ARS);
    }
}
