<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Conversiones reales USD↔ARS sacadas de las transferencias de Budge: la cotización que de verdad se aplicó.
        Schema::create('fx_conversions', function (Blueprint $t) {
            $t->id();
            $t->date('occurred_on')->index();
            $t->string('direction', 8);                 // sell_usd | buy_usd
            $t->string('from_account', 80);
            $t->string('to_account', 80);
            $t->char('from_currency', 4);
            $t->bigInteger('from_minor');
            $t->char('to_currency', 4);
            $t->bigInteger('to_minor');
            $t->decimal('rate', 12, 4);                 // ARS por USD
            // Los exports de Budge se solapan: la misma conversión puede venir en dos archivos.
            $t->char('fingerprint', 64)->unique();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_conversions');
    }
};
