<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.14 · Cierre diario de caja (antes en el portal anterior). Un registro por día: borrador → cerrado; solo el superusuario
 * reabre. Cada cierre sube la versión; el SICF-RD lo trae por la API firmada (control y conciliación, sin asiento) y
 * devuelve su referencia. Bitácora de eventos propia, además de la auditoría.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_closings', function (Blueprint $table) {
            $table->id();
            $table->date('report_date')->unique();
            $table->unsignedInteger('tickets_opened')->default(0);
            $table->unsignedInteger('tickets_closed')->default(0);
            $table->unsignedInteger('tickets_pending')->default(0);
            $table->unsignedInteger('tickets_total')->default(0);
            $table->decimal('transfer_income', 14, 2)->default(0);
            $table->decimal('cash_income', 14, 2)->default(0);
            $table->decimal('gross_income', 14, 2)->default(0);
            $table->decimal('office_expenses', 14, 2)->default(0);
            $table->decimal('petty_cash_expenses', 14, 2)->default(0);
            $table->decimal('total_expenses', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 12)->default('draft');           // draft | closed
            $table->unsignedInteger('version')->default(0);           // sube en cada cierre
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('updated_by')->constrained('users');
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users');
            $table->timestamp('reopened_at')->nullable();
            $table->string('sicf_reference', 60)->nullable();
            $table->unsignedInteger('sicf_version')->nullable();
            $table->timestamp('sicf_synced_at')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('daily_closing_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_closing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('event', 20);    // saved | closed | reopened | sicf
            $table->string('details', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_closing_events');
        Schema::dropIfExists('daily_closings');
    }
};
