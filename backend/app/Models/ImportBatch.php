<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportBatch extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            // Formato explícito: el cast 'date' pelado serializa "Y-m-d 00:00:00" y rompe las comparaciones
            // por igualdad en motores que guardan la fecha como texto (SQLite).
            'exported_on' => 'date:Y-m-d',
            'range_from' => 'date:Y-m-d',
            'range_to' => 'date:Y-m-d',
            'imported_at' => 'datetime',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
