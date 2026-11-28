<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.11 · Fase 8: Biblioteca de documentos (versiones, a quién va dirigido y constancia de lectura)
 * y mensajes de WhatsApp (plantillas y bitácora de envíos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_documents', function (Blueprint $table) {
            $table->id();
            $table->string('title', 190);
            $table->string('code', 60)->nullable()->unique();
            $table->string('category', 80)->index();
            $table->text('description')->nullable();
            $table->unsignedInteger('version')->default(0);
            // all = todos los usuarios · roles = solo los roles indicados
            $table->string('audience', 10)->default('all');
            $table->json('roles')->nullable();
            $table->boolean('requires_ack')->default(false);
            $table->string('status', 15)->default('active')->index(); // active · archived · missing_file
            $table->string('file_path', 255)->nullable();
            $table->string('file_name', 190)->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('library_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('file_path', 255);
            $table->string('file_name', 190);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('notes', 500)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['library_document_id', 'version']);
        });

        Schema::create('library_acknowledgments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 10)->default('web');
            $table->string('ip', 45)->nullable();
            $table->timestamp('acknowledged_at');
            $table->unique(['library_document_id', 'version', 'user_id'], 'library_ack_unique');
        });

        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->text('body');
            // Nombre de la plantilla aprobada en Meta (para escribir primero al cliente por la API)
            $table->string('meta_template', 120)->nullable();
            $table->string('meta_language', 10)->default('es');
            $table->boolean('auto')->default(false);
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('message_logs', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 15)->default('whatsapp');
            $table->string('mode', 10); // api · link
            $table->string('recipient', 30)->index();
            $table->string('template_key', 60)->nullable();
            $table->text('body')->nullable();
            $table->string('status', 15); // sent · failed · opened
            $table->string('provider_id', 190)->nullable();
            $table->string('error', 500)->nullable();
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->unsignedBigInteger('site_request_id')->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_logs');
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('library_acknowledgments');
        Schema::dropIfExists('library_versions');
        Schema::dropIfExists('library_documents');
    }
};
