<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Billeteras / medios de pago. El rol (fijos vs disponible) llega en la fase 2.
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->timestamps();
        });

        // La clasificación fijo/variable también llega en la fase 2.
        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->timestamps();
        });

        // Un lote = una exportación. Se identifica por origen + fecha de exportación + hash del contenido.
        Schema::create('import_batches', function (Blueprint $t) {
            $t->id();
            $t->string('source', 30);                   // 'budge_csv' | 'notion_bootstrap'
            $t->string('label');
            $t->date('exported_on');
            $t->date('range_from')->nullable();
            $t->date('range_to')->nullable();
            $t->char('content_sha256', 64);
            $t->unsignedInteger('rows_total');
            $t->unsignedInteger('rows_new');
            $t->unsignedInteger('rows_duplicate');
            $t->unsignedInteger('rows_transfer')->default(0);
            $t->timestamp('imported_at');
            // Reimportar el mismo archivo no puede crear otro lote.
            $t->unique(['source', 'exported_on', 'content_sha256'], 'batch_identity_unique');
        });

        Schema::create('transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('occurred_on')->index();
            $t->string('kind', 8);                      // expense | income
            $t->bigInteger('amount_minor');             // siempre positivo; el signo lo da `kind`
            $t->char('currency', 4);                    // moneda ORIGINAL (ARS | USD | USDT)
            $t->string('description');
            $t->text('note')->nullable();
            $t->boolean('is_pending')->default(false);
            // Garantía a nivel base de datos de que la misma fila no entra dos veces.
            $t->char('fingerprint', 64)->unique();
            $t->timestamps();

            $t->index(['occurred_on', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('import_batches');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('accounts');
    }
};
