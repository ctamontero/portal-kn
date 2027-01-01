<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.55 · Teléfonos de la flota inscritos en Kamsys MDM: ID corto y secreto de emergencia (cifrado) para calcular sus códigos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleet_phones', function (Blueprint $table) {
            $table->id();
            $table->string('short_id', 20)->unique();
            $table->string('fleet_label', 60)->nullable()->index();
            $table->text('emergency_secret');                  // cifrado con la APP_KEY
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('model', 120)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_phones');
    }
};
