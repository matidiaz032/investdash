<?php

namespace App\Models;

use App\Domain\Classification\ExpenseKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KindRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['kind' => ExpenseKind::class, 'seasonal' => 'boolean'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function isCategoryDefault(): bool
    {
        return $this->concept_key === '';
    }
}
