<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un resumen = un cierre de una tarjeta. NO se guarda el PDF ni su texto (traen domicilio, CUIT y
        // números de cuenta): solo lo extraído, el hash del archivo y los controles de integridad.
        Schema::create('card_statements', function (Blueprint $t) {
            $t->id();
            $t->string('issuer', 20);                                   // naranja_x | visa | mastercard
            $t->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $t->date('closing_on');
            $t->date('due_on')->index();
            $t->string('status', 12)->default('proposed');              // proposed | confirmed
            $t->boolean('checks_ok');
            $t->bigInteger('balance_ars_minor');                        // lo que hay que pagar, en pesos
            $t->bigInteger('balance_usd_minor')->default(0);            // y en dólares (Visa/MasterCard)
            $t->bigInteger('previous_ars_minor')->nullable();
            $t->bigInteger('previous_usd_minor')->nullable();
            $t->bigInteger('minimum_ars_minor')->nullable();
            $t->json('future_installments')->nullable();               // AAAA-MM => total de cuotas ya comprometidas
            $t->json('checks');                                         // [{name, expected, actual, currency, ok}]
            $t->json('warnings')->nullable();
            $t->char('file_sha256', 64);
            $t->string('source_name');                                  // nombre original del archivo
            $t->timestamp('parsed_at');
            $t->timestamp('confirmed_at')->nullable();
            // Un mismo resumen puede llegar con distinto nombre de archivo (Visa-Abril y Visa-Mayo eran el mismo):
            // la identidad es emisor + fecha de cierre.
            $t->unique(['issuer', 'closing_on']);
        });

        Schema::create('card_statement_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_statement_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->date('occurred_on')->nullable();
            $t->string('description');
            $t->string('kind', 12);                                     // App\Domain\Statements\StatementLineKind
            $t->char('currency', 4);
            $t->bigInteger('amount_minor');                             // con signo: pagos y devoluciones restan
            $t->unsignedSmallInteger('installment_number')->nullable();
            $t->unsignedSmallInteger('installment_total')->nullable();
            $t->string('reference', 40)->nullable();                    // comprobante / cupón
            // Si este consumo ya está cargado como gasto individual en el ledger (en la cuenta de la tarjeta).
            $t->foreignId('matched_transaction_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            $t->index(['card_statement_id', 'position']);
        });

        // El pago de cada resumen: qué fila del ledger (categoría "Cards") lo cubrió, o por qué no se encontró.
        Schema::create('card_statement_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_statement_id')->constrained()->cascadeOnDelete();
            $t->char('currency', 4);
            $t->bigInteger('expected_minor');
            $t->foreignId('transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->bigInteger('difference_minor')->nullable();             // pagado - esperado
            $t->string('status', 10);                                   // matched | mismatch | missing | pending
            $t->unique(['card_statement_id', 'currency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_statement_payments');
        Schema::dropIfExists('card_statement_lines');
        Schema::dropIfExists('card_statements');
    }
};
