<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de instrumentos del fondo de emergencia.
        Schema::create('fund_instruments', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();            // estable: lo usa el frontend y el JSON legacy
            $t->string('name');
            $t->string('short_name', 40);
            $t->string('platform', 40);
            $t->string('currency', 4);                  // App\Domain\Money\Currency
            $t->string('liquidity', 20);
            $t->decimal('annual_yield', 7, 4)->default(0);   // 0.0663 = 6,63%
            $t->decimal('target_share', 5, 4)->default(0);   // 0.4000 = 40% de cada aporte nuevo
            $t->bigInteger('min_units_minor')->nullable();   // mínimo de suscripción, en unidad menor
            $t->string('color', 9)->nullable();
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestamps();
        });

        // Saldo actual por instrumento (fuente de verdad del acumulado).
        Schema::create('fund_balances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fund_instrument_id')->unique()->constrained()->restrictOnDelete();
            $t->bigInteger('units_minor');              // unidad menor de la moneda del instrumento
            $t->timestamps();
        });

        // Ledger: lo que se aportó cada mes.
        Schema::create('fund_contributions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('legacy_id')->nullable()->unique(); // id del JSON viejo: clave de idempotencia
            $t->date('contributed_on')->index();
            $t->bigInteger('income_minor');             // ARS, centavos
            $t->bigInteger('amount_minor');             // ARS, centavos
            $t->decimal('fx_rate', 12, 4);              // ARS por USD usado ese día
            $t->timestamps();
        });

        Schema::create('fund_contribution_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fund_contribution_id')->constrained()->cascadeOnDelete();
            $t->foreignId('fund_instrument_id')->constrained()->restrictOnDelete();
            $t->bigInteger('ars_minor');                // equivalente en ARS, centavos
            $t->bigInteger('units_minor');              // en la moneda del instrumento
            $t->unique(['fund_contribution_id', 'fund_instrument_id'], 'alloc_contribution_instrument_unique');
        });

        // Configuración escalar y estructuras pequeñas (p. ej. opciones de estacionamiento de USD).
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->json('value');
            $t->timestamps();
        });

        // Copia cruda de cada archivo legacy importado: auditoría y rollback.
        Schema::create('legacy_snapshots', function (Blueprint $t) {
            $t->id();
            $t->string('source', 40);
            $t->unsignedInteger('rev');
            $t->char('sha256', 64)->unique();           // mismo archivo => mismo hash => no se reimporta
            $t->longText('payload');
            $t->timestamp('imported_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_snapshots');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('fund_contribution_allocations');
        Schema::dropIfExists('fund_contributions');
        Schema::dropIfExists('fund_balances');
        Schema::dropIfExists('fund_instruments');
    }
};
