<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Compromisos en cuotas. Se guarda el ANCLA (la cuota N se cobró en el mes M) y no la lista de cuotas:
        // el calendario se deduce (App\Domain\Commitments\InstallmentPlan), así que corregir un dato corrige todo.
        Schema::create('commitments', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('kind', 12);                         // App\Domain\Commitments\CommitmentKind
            $t->char('currency', 4);                        // ARS | USD (moneda ORIGINAL de la cuota)
            $t->bigInteger('installment_minor');
            $t->unsignedSmallInteger('total_installments');
            $t->unsignedSmallInteger('anchor_number');      // número de cuota que se cobró en anchor_month
            $t->char('anchor_month', 7);                    // mes de VENCIMIENTO (cuando sale la plata)
            $t->char('cancelled_from', 7)->nullable();      // desde este mes ya no se cobra (pago anticipado / cancelación)
            $t->foreignId('account_id')->nullable()->constrained()->nullOnDelete();  // tarjeta o billetera
            // Clave natural para que un importador de resúmenes (fase 5) pueda re-cargar sin duplicar.
            $t->string('external_ref', 120)->nullable()->unique();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commitments');
    }
};
