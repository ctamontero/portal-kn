<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.39 · Envíos por correo de los comprobantes de pago (individuales y masivos), con su estado por empleado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payslip_mails', function (Blueprint $table) {
            $table->id();
            $table->string('batch', 36)->nullable()->index();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10);            // sicf | anterior
            $table->unsignedBigInteger('payslip_ref'); // id del volante en el SICF o entrada del portal anterior
            $table->string('period', 200);
            $table->string('concept', 200)->nullable();
            $table->decimal('net', 12, 2)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('status', 10)->default('pending')->index();   // pending | sending | sent | failed | skipped
            $table->string('error', 500)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payslip_mails');
    }
};
