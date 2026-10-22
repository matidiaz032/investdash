<?php

namespace App\Models;

use App\Domain\Savings\SavingsEntryType;
use Illuminate\Database\Eloquent\Model;

class SavingsEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_type' => SavingsEntryType::class, 'occurred_on' => 'date:Y-m-d'];
    }
}
