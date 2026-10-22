<?php

namespace App\Models;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\Statements\StatementIssuer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CardStatement extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'issuer' => StatementIssuer::class,
            'closing_on' => 'date:Y-m-d',
            'due_on' => 'date:Y-m-d',
            'checks_ok' => 'boolean',
            'future_installments' => 'array',
            'checks' => 'array',
            'warnings' => 'array',
            'parsed_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CardStatementLine::class)->orderBy('position');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CardStatementPayment::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }

    /** @return array<string, int> moneda => saldo a pagar, solo las monedas con deuda positiva */
    public function amountsDue(): array
    {
        return array_filter(['ARS' => (int) $this->balance_ars_minor, 'USD' => (int) $this->balance_usd_minor], fn ($m) => $m > 0);
    }

    public function money(string $currency, int $minor): Money
    {
        return new Money($minor, Currency::from($currency));
    }
}
