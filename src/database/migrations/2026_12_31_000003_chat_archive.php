<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 2.53 · KN Chat: las conversaciones de órdenes cerradas o canceladas pasan al historial. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index()->after('closed_by');
        });
        // las órdenes que ya estaban cerradas por la oficina o canceladas
        DB::table('chat_conversations')->whereNotNull('work_order_id')
            ->whereIn('work_order_id', DB::table('work_orders')->where('status', 'cancelled')->orWhereNotNull('closed_at')->select('id'))
            ->update(['archived_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('chat_conversations', fn (Blueprint $table) => $table->dropColumn('archived_at'));
    }
};
