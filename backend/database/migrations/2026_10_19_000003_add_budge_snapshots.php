<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // En Budge cada cuenta tiene UNA moneda ("Brubank" ARS y "Brubank USD" son cuentas distintas).
        Schema::table('accounts', function (Blueprint $t) {
            $t->char('currency', 4)->nullable()->after('name');
            $t->boolean('is_savings')->default(false)->after('currency');
        });

        // Foto de saldos al momento de cada exportación (se conserva el historial).
        Schema::create('account_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->char('currency', 4);
            $t->bigInteger('balance_minor');
            $t->bigInteger('available_minor');
            $t->bigInteger('credit_limit_minor')->default(0);
            $t->unique(['import_batch_id', 'account_id']);
        });

        // Metas ("goals") de Budge, también como foto por exportación. Cada monto va en SU moneda.
        Schema::create('goal_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->bigInteger('required_minor');
            $t->char('required_currency', 4);
            $t->bigInteger('accumulated_minor');
            $t->char('accumulated_currency', 4);
            $t->date('planned_on')->nullable();
            $t->string('category')->nullable();
            $t->text('description')->nullable();
            $t->unique(['import_batch_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_snapshots');
        Schema::dropIfExists('account_snapshots');
        Schema::table('accounts', function (Blueprint $t) {
            $t->dropColumn(['currency', 'is_savings']);
        });
    }
};
