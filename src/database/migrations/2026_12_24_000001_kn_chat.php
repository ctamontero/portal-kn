<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.42 · KN Chat: conversaciones directas, de grupo, de cada orden y (más adelante) de clientes por WhatsApp.
 * Los mensajes no se editan ni se borran: un mensaje retirado queda marcado y el supervisor lo sigue viendo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10)->index();              // direct | group | order | client
            $table->string('title', 150)->nullable();
            $table->string('direct_key', 40)->nullable()->unique();   // «userA-userB» para no repetir la directa
            $table->foreignId('work_order_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('chat_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10)->default('member');    // admin | member | reader (solo lectura)
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->unsignedBigInteger('last_delivered_message_id')->default(0);
            $table->boolean('muted')->default(false);
            $table->timestamps();
            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'left_at']);
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sender_kind', 10)->default('user');   // user | system | agent | client
            $table->string('sender_name', 120)->nullable();         // clientes y agentes (no son usuarios)
            $table->string('kind', 10)->default('text');            // text | image | audio | file | location | system
            $table->text('body')->nullable();
            $table->foreignId('reply_to_id')->nullable()->constrained('chat_messages')->nullOnDelete();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name', 200)->nullable();
            $table->string('attachment_mime', 100)->nullable();
            $table->unsignedInteger('attachment_size')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('mentions')->nullable();
            $table->string('audience', 10)->default('internal');   // internal | client (fase de clientes)
            $table->string('channel', 10)->default('portal');      // portal | app | whatsapp | telegram | system
            $table->string('external_id', 120)->nullable();
            $table->string('client_uuid', 40)->nullable();          // evita duplicados si la app reintenta
            $table->timestamp('retracted_at')->nullable();
            $table->foreignId('retracted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['conversation_id', 'id']);
            $table->unique(['conversation_id', 'client_uuid']);
        });

        // Períodos de integración con el cliente (se usan en la fase de clientes por WhatsApp)
        Schema::create('chat_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->string('kind', 20);   // tech_sees_client | client_sees_tech
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();   // el técnico
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at');
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->index(['conversation_id', 'kind', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_integrations');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_participants');
        Schema::dropIfExists('chat_conversations');
    }
};
