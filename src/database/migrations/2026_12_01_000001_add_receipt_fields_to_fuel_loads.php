<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.12 · Datos del comprobante de combustible (leídos con IA en el SICF o escritos a mano). Todos opcionales. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fuel_loads', function (Blueprint $table) {
            $table->decimal('price_per_gallon', 10, 2)->nullable()->after('amount');
            $table->decimal('itbis', 12, 2)->nullable()->after('price_per_gallon');
            $table->string('fuel_type', 60)->nullable()->after('itbis');
            $table->string('supplier_rnc', 11)->nullable()->after('station');
            $table->string('ncf', 13)->nullable()->after('supplier_rnc');
            $table->date('receipt_date')->nullable()->after('ncf');
            $table->string('security_code', 10)->nullable()->after('receipt_date');
            $table->string('receipt_payment_method', 40)->nullable()->after('security_code');
            $table->string('ai_confidence', 10)->nullable()->after('receipt_payment_method');
        });
    }

    public function down(): void
    {
        Schema::table('fuel_loads', function (Blueprint $table) {
            $table->dropColumn(['price_per_gallon', 'itbis', 'fuel_type', 'supplier_rnc', 'ncf', 'receipt_date', 'security_code', 'receipt_payment_method', 'ai_confidence']);
        });
    }
};
