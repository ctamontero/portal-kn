<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditLogger;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_model_refuses_update_and_delete(): void
    {
        $log = app(AuditLogger::class)->record('prueba.creada', null, 'Prueba', null, ['a' => 1], 'motivo');

        try {
            $log->update(['action' => 'alterada']);
            $this->fail('La auditoría no debe poder modificarse.');
        } catch (\LogicException) {
            $this->assertSame('prueba.creada', AuditLog::find($log->id)->action);
        }

        $this->expectException(\LogicException::class);
        $log->delete();
    }

    public function test_database_triggers_block_direct_changes(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Solo aplica en MySQL/MariaDB.');
        }
        $triggers = collect(DB::select('SHOW TRIGGERS'))->pluck('Trigger')->all();
        if (! in_array('audit_logs_no_update', $triggers, true)) {
            $this->markTestSkipped('Los triggers no existen en la base de pruebas (el instalador los crea como root en producción).');
        }
        $id = app(AuditLogger::class)->record('prueba.trigger', null)->id;

        try {
            DB::table('audit_logs')->where('id', $id)->update(['action' => 'x']);
            $this->fail('El trigger debía bloquear el UPDATE.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('solo inserción', $e->getMessage());
        }
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('audit_logs')->where('id', $id)->delete();
    }
}
