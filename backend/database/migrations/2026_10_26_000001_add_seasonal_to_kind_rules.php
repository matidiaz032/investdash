<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gasto fijo cuyo monto depende de la estación (luz, gas). Cambia cómo se estima el fijo del mes.
        Schema::table('kind_rules', function (Blueprint $t) {
            $t->boolean('seasonal')->default(false)->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('kind_rules', function (Blueprint $t) {
            $t->dropColumn('seasonal');
        });
    }
};
