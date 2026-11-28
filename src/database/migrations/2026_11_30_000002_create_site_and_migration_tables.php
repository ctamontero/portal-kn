<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.11 · Fase 9: bitácora de la migración del portal anterior.
 * Fase 10: sitio público (contenido editable) y solicitudes de servicio que llegan a la oficina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_import_runs', function (Blueprint $table) {
            $table->id();
            $table->string('module', 30)->index();
            $table->boolean('dry_run')->default(false);
            $table->json('stats');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_id')->nullable()->unique()->after('notes');
        });
        Schema::table('fuel_loads', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_id')->nullable()->unique()->after('sicf_synced_at');
        });

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->json('content');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('site_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('kind', 15)->default('service'); // service · contact · support
            $table->string('name', 120);
            $table->string('phone', 30);
            $table->string('email', 190)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('plan', 80)->nullable();
            $table->text('message')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('coverage', 12)->nullable(); // available · coverage · nearby · outside
            $table->string('status', 12)->default('new')->index(); // new · contacted · converted · discarded
            $table->string('notes', 1000)->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_requests');
        Schema::dropIfExists('site_settings');
        Schema::table('fuel_loads', fn (Blueprint $t) => $t->dropColumn('legacy_id'));
        Schema::table('vehicles', fn (Blueprint $t) => $t->dropColumn('legacy_id'));
        Schema::dropIfExists('legacy_import_runs');
    }
};
