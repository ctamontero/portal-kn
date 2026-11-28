<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.19 · Cierre diario: justificación de los gastos de caja general y caja chica, y aprobación (gerente, encargado o superusuario). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->text('office_expenses_note')->nullable()->after('office_expenses');
            $table->text('petty_cash_note')->nullable()->after('petty_cash_expenses');
            $table->foreignId('approved_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->string('approval_note', 500)->nullable()->after('approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['office_expenses_note', 'petty_cash_note', 'approved_at', 'approval_note']);
        });
    }
};
