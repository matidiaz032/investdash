<?php

use App\Domain\Classification\ConceptKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $t) {
            $t->string('role', 20)->nullable()->after('is_savings'); // App\Domain\Classification\WalletRole
        });

        Schema::table('transactions', function (Blueprint $t) {
            // Descripción normalizada: permite clasificar por concepto sin normalizar en cada consulta.
            $t->string('concept_key', ConceptKey::MAX_LENGTH)->default('')->after('description');
            $t->index('concept_key');
        });

        // Reglas de clasificación. concept_key = '' significa "default de toda la categoría"
        // (se usa '' y no NULL porque en un índice único los NULL no cuentan como iguales).
        Schema::create('kind_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('category_id')->constrained()->cascadeOnDelete();
            $t->string('concept_key', ConceptKey::MAX_LENGTH)->default('');
            $t->string('kind', 10);                     // App\Domain\Classification\ExpenseKind
            $t->timestamps();
            $t->unique(['category_id', 'concept_key']);
        });

        // Backfill de lo ya importado.
        DB::table('transactions')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                DB::table('transactions')->where('id', $row->id)->update(['concept_key' => ConceptKey::from($row->description)]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kind_rules');
        Schema::table('transactions', function (Blueprint $t) {
            $t->dropIndex(['concept_key']);
            $t->dropColumn('concept_key');
        });
        Schema::table('accounts', function (Blueprint $t) {
            $t->dropColumn('role');
        });
    }
};
