<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.24 · KB (base de conocimiento): la Biblioteca suma guías interactivas paso a paso (con imágenes,
 * lista de chequeo y video) y se ordena en secciones: ONU, Instalaciones, Manuales y Políticas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('library_documents', function (Blueprint $table) {
            $table->string('kind', 10)->default('file')->after('category');      // file · guide
            $table->string('section', 20)->nullable()->index()->after('kind');    // onu · instalaciones · manuales · politicas
            $table->unsignedInteger('sort')->default(0)->after('section');
            $table->json('body')->nullable()->after('description');               // guía: resumen, pasos, chequeo, errores
            $table->string('video_path', 255)->nullable()->after('sha256');
            $table->string('video_name', 190)->nullable()->after('video_path');
            $table->string('video_mime', 60)->nullable()->after('video_name');
            $table->unsignedBigInteger('video_size')->nullable()->after('video_mime');
        });

        Schema::create('library_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_document_id')->constrained()->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('name', 190);
            $table->string('mime', 60);
            $table->unsignedBigInteger('size');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_assets');
        Schema::table('library_documents', function (Blueprint $table) {
            $table->dropColumn(['kind', 'section', 'sort', 'body', 'video_path', 'video_name', 'video_mime', 'video_size']);
        });
    }
};
