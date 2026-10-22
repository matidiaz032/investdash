<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 'discretionary' tiene 13 caracteres: la columna era de 10.
        Schema::table('kind_rules', function ($t) {
            $t->string('kind', 16)->change();
        });

        // Los dos valores viejos pasan al nivel más cercano. Es solo un piso seguro: la inferencia fina por concepto
        // (php artisan classification:infer-levels) los reasigna después y el usuario revisa.
        DB::table('kind_rules')->where('kind', 'fixed')->update(['kind' => 'committed']);
        DB::table('kind_rules')->where('kind', 'variable')->update(['kind' => 'occasional']);
    }

    public function down(): void
    {
        DB::table('kind_rules')->whereIn('kind', ['committed', 'essential'])->update(['kind' => 'fixed']);
        DB::table('kind_rules')->whereIn('kind', ['occasional', 'discretionary'])->update(['kind' => 'variable']);
        Schema::table('kind_rules', function ($t) {
            $t->string('kind', 10)->change();
        });
    }
};
