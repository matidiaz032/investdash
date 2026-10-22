<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FundContributionAllocation extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function contribution(): BelongsTo
    {
        return $this->belongsTo(FundContribution::class, 'fund_contribution_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(FundInstrument::class, 'fund_instrument_id');
    }
}
