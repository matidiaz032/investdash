<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tasa anual que el usuario fija a mano para una categoría en una moneda. Pisa a la tendencia propia.
        Schema::create('inflation_overrides', function (Blueprint $t) {
            $t->id();
            $t->foreignId('category_id')->constrained()->cascadeOnDelete();
            $t->char('currency', 4);
            $t->decimal('annual_percent', 8, 4);        // 30 = 30% anual; puede ser negativa
            $t->string('note')->nullable();
            $t->timestamps();

            // Una sola tasa por (categoría, moneda): guardar dos veces lo mismo actualiza, no duplica.
            $t->unique(['category_id', 'currency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inflation_overrides');
    }
};
