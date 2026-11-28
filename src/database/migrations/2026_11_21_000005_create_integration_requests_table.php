<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Peticiones firmadas recibidas de otros sistemas (el SICF-RD).
 * El nonce único impide reutilizar una petición capturada (replay) y el
 * registro deja trazabilidad de cada llamada de integración.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_requests', function (Blueprint $table) {
            $table->id();
            $table->string('client', 40);
            $table->string('nonce', 64);
            $table->string('method', 10);
            $table->string('path', 255);
            $table->unsignedSmallInteger('status')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->unique(['client', 'nonce']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_requests');
    }
};
