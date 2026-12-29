<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.49 · Acceso facial: rostro registrado por usuario (huellas numéricas cifradas) y última entrada con contraseña. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->longText('embeddings');                 // cifrado con la APP_KEY
            $table->json('photos')->nullable();             // rutas privadas de las fotos del registro
            $table->unsignedTinyInteger('samples')->default(0);
            $table->timestamp('consent_signed_at')->nullable();
            $table->foreignId('consent_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('enrolled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unsignedTinyInteger('failures')->default(0);
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_login_at')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('password_login_at'));
        Schema::dropIfExists('face_profiles');
    }
};
