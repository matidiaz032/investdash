<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ahorro de mayor riesgo: UN solo balde, sin instrumentos concretos. Se lleva un registro de lo que
        // se aportó, lo que se retiró y cuánto vale hoy (tasación manual). Todo en ARS.
        Schema::create('savings_entries', function (Blueprint $t) {
            $t->id();
            $t->string('entry_type', 12);               // contribution | withdrawal | valuation
            $t->date('occurred_on');
            $t->bigInteger('amount_minor');             // aporte/retiro: monto; tasación: valor TOTAL del balde ese día
            $t->string('note')->nullable();
            $t->timestamps();

            $t->index(['occurred_on', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_entries');
    }
};
