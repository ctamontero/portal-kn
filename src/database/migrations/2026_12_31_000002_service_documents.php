<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.52 · Datos de la empresa para los documentos de clientes, planes, y el contrato u hoja de servicio de cada orden. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_settings', function (Blueprint $table) {
            $table->id();
            $table->string('legal_name', 160)->nullable();
            $table->string('brand', 120)->nullable();
            $table->string('rnc', 30)->nullable();
            $table->string('address', 250)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('representative', 120)->nullable();
            $table->string('representative_title', 80)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('whatsapp', 40)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('support_hours', 160)->nullable();
            $table->string('indotel', 160)->nullable();
            $table->unsignedSmallInteger('install_meters')->default(150);
            $table->decimal('install_cost', 12, 2)->default(0);
            $table->decimal('reconnection_fee', 12, 2)->default(0);
            $table->decimal('temp_suspension_fee', 12, 2)->default(0);
            $table->decimal('deposit', 12, 2)->default(0);
            $table->unsignedTinyInteger('suspend_after_days')->default(5);
            $table->unsignedTinyInteger('terminate_after_months')->default(3);
            $table->unsignedTinyInteger('default_billing_day')->default(1);
            $table->json('plans')->nullable();
            $table->boolean('require_documents')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('work_order_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->unique()->constrained('work_orders')->cascadeOnDelete();
            $table->string('kind', 12);   // contract | support
            $table->string('number', 20)->unique();
            $table->string('nic', 60)->nullable()->index();
            $table->string('client_name', 160)->nullable();
            $table->json('data');
            $table->json('company')->nullable();   // copia de los datos de la empresa al firmar
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('sent_to', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_documents');
        Schema::dropIfExists('company_settings');
    }
};
