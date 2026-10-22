<?php

namespace App\Domain\Statements;

enum StatementIssuer: string
{
    case NaranjaX = 'naranja_x';
    case Visa = 'visa';
    case Mastercard = 'mastercard';

    public function label(): string
    {
        return match ($this) {
            self::NaranjaX => 'Naranja X',
            self::Visa => 'Visa',
            self::Mastercard => 'MasterCard',
        };
    }
}
