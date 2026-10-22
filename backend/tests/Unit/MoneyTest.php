<?php

namespace Tests\Unit;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_from_float_absorbs_binary_error(): void
    {
        // 150.03 * 100 = 15002.999999999998 en float: tiene que caer en 15003, no en 15002.
        $this->assertSame(15003, Money::fromFloat(150.03, Currency::USD)->minor);
        $this->assertSame(20080000, Money::fromFloat(20.08, Currency::USDT)->minor);
        $this->assertSame(33167000, Money::fromFloat(331670, Currency::ARS)->minor);
    }

    public function test_each_currency_has_its_own_scale(): void
    {
        $this->assertSame(2, Currency::ARS->scale());
        $this->assertSame(2, Currency::USD->scale());
        $this->assertSame(6, Currency::USDT->scale());
    }

    public function test_decimal_string_roundtrip_without_floats(): void
    {
        $this->assertSame('150.03', Money::fromDecimalString('150.03', Currency::USD)->toDecimalString());
        $this->assertSame('46.000000', Money::fromDecimalString('46', Currency::USDT)->toDecimalString());
        $this->assertSame('-0.78', Money::fromDecimalString('-0.78', Currency::USD)->toDecimalString());
        $this->assertSame('0.05', (new Money(5, Currency::ARS))->toDecimalString());
    }

    public function test_rejects_more_decimals_than_the_currency_allows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromDecimalString('1.234', Currency::ARS);
    }

    public function test_rejects_garbage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromDecimalString('1,5', Currency::ARS);
    }

    public function test_arithmetic_within_the_same_currency(): void
    {
        $a = Money::fromFloat(10.10, Currency::USD);
        $b = Money::fromFloat(0.20, Currency::USD);

        $this->assertSame('10.30', $a->plus($b)->toDecimalString());
        $this->assertSame('9.90', $a->minus($b)->toDecimalString());
        $this->assertTrue($a->equals(new Money(1010, Currency::USD)));
    }

    public function test_cannot_mix_currencies_without_explicit_conversion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromFloat(1, Currency::ARS)->plus(Money::fromFloat(1, Currency::USD));
    }
}
