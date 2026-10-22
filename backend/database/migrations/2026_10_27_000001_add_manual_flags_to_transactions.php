<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $t) {
            // Cargado a mano desde la app (no viene de un import). Solo estos se pueden borrar.
            $t->boolean('is_manual')->default(false)->after('is_pending');
            // Última vez que se editó una fila importada; sirve para marcarla como "editada" en la pantalla.
            $t->timestamp('edited_at')->nullable()->after('is_manual');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $t) {
            $t->dropColumn(['is_manual', 'edited_at']);
        });
    }
};
