<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cotización USD→ARS. Se guarda cada una con su origen para poder explicar de dónde salió el número usado.
        Schema::create('fx_rates', function (Blueprint $t) {
            $t->id();
            $t->date('rate_date');
            $t->string('source', 10);                   // official | manual
            $t->decimal('buy', 12, 4);                  // lo que pagan por tus dólares (la que sirve para valuar ingresos)
            $t->decimal('sell', 12, 4);
            $t->timestamps();

            // Una por día y origen: refrescar dos veces el mismo día actualiza, no duplica.
            $t->unique(['rate_date', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_rates');
    }
};
