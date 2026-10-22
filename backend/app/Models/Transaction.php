<?php

namespace App\Models;

use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transaction extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date:Y-m-d',
            'kind' => TransactionKind::class,
            'is_pending' => 'boolean',
            'is_manual' => 'boolean',
            'edited_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    public function amount(): Money
    {
        return new Money($this->amount_minor, Currency::from(trim($this->currency)));
    }
}
