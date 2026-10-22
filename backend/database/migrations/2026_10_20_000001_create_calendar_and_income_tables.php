<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un calendario = una capa de feriados de un año, con la fuente que lo respalda.
        // Una capa "region" (Comunidad de Madrid: ya incluye las nacionales que rigen allí) y una "city" (fiestas locales).
        Schema::create('holiday_calendars', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->string('scope', 10);                    // region | city
            $t->string('label');
            $t->string('status', 12);                   // official | provisional
            $t->string('source_title', 500);
            $t->string('source_url', 500);
            $t->date('published_on')->nullable();
            $t->string('cross_check', 500)->nullable();
            $t->char('content_sha256', 64);             // mismo archivo => no se reimporta
            $t->timestamp('loaded_at');
            $t->unique(['year', 'scope']);
        });

        Schema::create('holidays', function (Blueprint $t) {
            $t->id();
            $t->foreignId('holiday_calendar_id')->constrained()->cascadeOnDelete();
            $t->date('date')->index();
            $t->string('name');
            $t->unique(['holiday_calendar_id', 'date']);
        });

        // Cobros reales de Kunn, uno por mes TRABAJADO (el cobro llega el mes siguiente).
        Schema::create('income_collections', function (Blueprint $t) {
            $t->id();
            $t->char('work_month', 7)->unique();        // AAAA-MM del mes trabajado
            $t->char('currency', 4)->default('USD');
            $t->bigInteger('invoiced_gross_minor')->nullable();   // total de la factura (manual o leído de la factura)
            $t->bigInteger('paypal_fee_minor')->nullable();       // comisión real de PayPal (manual, por cobro)
            $t->bigInteger('received_net_minor')->nullable();     // lo que efectivamente entró
            $t->date('received_on')->nullable();
            $t->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('income_collections');
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('holiday_calendars');
    }
};
