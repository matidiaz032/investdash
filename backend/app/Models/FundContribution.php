<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FundContribution extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['contributed_on' => 'date:Y-m-d'];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(FundContributionAllocation::class);
    }
}
