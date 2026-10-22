<?php

namespace App\Domain\Money;

use InvalidArgumentException;

/**
 * Value object inmutable: un monto entero en la unidad menor de su moneda.
 *
 * Nunca se guarda float. El único punto donde entra un float es fromFloat(),
 * pensado para el borde con datos legacy (JSON del frontend), y redondea al
 * entero más cercano para absorber el error binario (150.03 -> 15003).
 */
final readonly class Money
{
    public function __construct(
        public int $minor,
        public Currency $currency,
    ) {
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    public static function fromFloat(float|int $amount, Currency $currency): self
    {
        return new self((int) round($amount * $currency->factor()), $currency);
    }

    /** "1234.56" -> 123456 (ARS). Rechaza más decimales de los que admite la moneda. */
    public static function fromDecimalString(string $amount, Currency $currency): self
    {
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', trim($amount), $m)) {
            throw new InvalidArgumentException("Monto inválido: '{$amount}'");
        }
        $decimals = $m[3] ?? '';
        if (strlen($decimals) > $currency->scale()) {
            throw new InvalidArgumentException(
                "'{$amount}' tiene más de {$currency->scale()} decimales para {$currency->value}"
            );
        }
        $minor = (int) ($m[2] . str_pad($decimals, $currency->scale(), '0'));

        return new self($m[1] === '-' ? -$minor : $minor, $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minor === $other->minor;
    }

    /** "150.03" (siempre con todos los decimales de la escala, sin pasar por float). */
    public function toDecimalString(): string
    {
        $abs = abs($this->minor);
        $scale = $this->currency->scale();
        $int = intdiv($abs, $this->currency->factor());
        $frac = str_pad((string) ($abs % $this->currency->factor()), $scale, '0', STR_PAD_LEFT);

        return ($this->minor < 0 ? '-' : '') . $int . '.' . $frac;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(
                "No se pueden operar {$this->currency->value} y {$other->currency->value} sin conversión explícita"
            );
        }
    }
}
