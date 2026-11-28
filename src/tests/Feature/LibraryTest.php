<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LibraryDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.11 · Fase 8: biblioteca con versiones, público por roles y constancia «Leí y acepto» (web y app). */
class LibraryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    private function pdf(string $name = 'reglamento.pdf', string $content = '%PDF-1.4 reglamento v1'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    public function test_publish_versions_audience_and_acknowledgment_on_web(): void
    {
        $manager = $this->userWithRoles('gerente');
        $tech = $this->userWithRoles('tecnico');
        $office = $this->userWithRoles('secretaria');

        $this->actingAs($tech)->get(route('library.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('library.store'), [
            'title' => 'Reglamento Interno de Trabajo', 'code' => 'rit-06/2025', 'category' => 'Reglamentos', 'audience' => 'all',
            'requires_ack' => 1, 'file' => $this->pdf(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $rit = LibraryDocument::where('code', 'RIT-06/2025')->firstOrFail();
        $this->assertSame(1, $rit->version);
        $this->assertSame('active', $rit->status);
        Storage::disk('local')->assertExists($rit->file_path);

        // Solo para gerencia
        $this->actingAs($manager)->post(route('library.store'), [
            'title' => 'Escala salarial', 'category' => 'Políticas', 'audience' => 'roles', 'roles' => ['gerente'], 'file' => $this->pdf('escala.pdf', 'x'),
        ])->assertSessionHasNoErrors();
        $private = LibraryDocument::where('title', 'Escala salarial')->firstOrFail();
        $this->actingAs($manager)->post(route('library.store'), ['title' => 'Sin roles', 'category' => 'Otros', 'audience' => 'roles', 'file' => $this->pdf('a.pdf', 'y')])
            ->assertSessionHasErrors('title');
        $this->actingAs($manager)->post(route('library.store'), ['title' => 'Ejecutable', 'category' => 'Otros', 'audience' => 'all',
            'file' => UploadedFile::fake()->createWithContent('virus.exe', 'MZ')])->assertSessionHasErrors('title');

        $this->actingAs($tech)->get(route('library.index'))->assertOk()->assertSee('Reglamento Interno de Trabajo')
            ->assertDontSee('Escala salarial')->assertSee('Por leer y aceptar')->assertSee('1 documento(s) por leer');
        $this->actingAs($tech)->get(route('library.show', $private))->assertNotFound();
        $this->actingAs($tech)->get(route('library.download', $private))->assertNotFound();
        $this->actingAs($tech)->get(route('library.download', $rit))->assertOk();

        $this->actingAs($tech)->post(route('library.ack', $rit))->assertSessionHasNoErrors();
        $this->actingAs($tech)->post(route('library.ack', $rit))->assertSessionHasNoErrors(); // repetir no duplica
        $this->assertDatabaseCount('library_acknowledgments', 1);
        $this->actingAs($tech)->get(route('library.index'))->assertSee('Leído y aceptado')->assertDontSee('por leer y aceptar');

        // Nueva versión: hay que aceptarla otra vez; la anterior queda en el historial
        $this->actingAs($manager)->put(route('library.update', $rit), [
            'title' => 'Reglamento Interno de Trabajo', 'code' => 'RIT-06/2025', 'category' => 'Reglamentos', 'audience' => 'all',
            'requires_ack' => 1, 'file' => $this->pdf('reglamento-v2.pdf', '%PDF-1.4 reglamento v2'), 'notes' => 'Horario nuevo',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $rit->fresh()->version);
        $this->assertDatabaseCount('library_versions', 3);
        $this->actingAs($tech)->get(route('library.index'))->assertSee('Por leer y aceptar');
        $this->actingAs($manager)->get(route('library.show', $rit))->assertOk()->assertSee('Constancias · 0 de')->assertSee('Horario nuevo');

        // El mismo archivo otra vez no crea versión
        $this->actingAs($manager)->put(route('library.update', $rit), ['title' => 'Reglamento Interno de Trabajo', 'category' => 'Reglamentos',
            'audience' => 'all', 'file' => $this->pdf('igual.pdf', '%PDF-1.4 reglamento v2')])->assertSessionHasErrors('title');

        // Archivado: ya no aparece para el personal
        $this->actingAs($manager)->put(route('library.archive', $rit), ['archived' => 1])->assertSessionHasNoErrors();
        $this->actingAs($office)->get(route('library.index'))->assertDontSee('Reglamento Interno de Trabajo');
        $this->actingAs($office)->post(route('library.ack', $rit))->assertSessionHasErrors('ack');
        $this->assertDatabaseHas('audit_logs', ['action' => 'library.version_uploaded']);
    }

    public function test_app_lists_downloads_and_acknowledges(): void
    {
        $manager = $this->userWithRoles('gerente');
        $employee = Employee::factory()->create();
        $tech = $this->userWithRoles('tecnico');
        $tech->forceFill(['employee_id' => $employee->id])->save();
        $this->actingAs($manager)->post(route('library.store'), ['title' => 'Política de uso de vehículos', 'category' => 'Políticas',
            'audience' => 'roles', 'roles' => ['tecnico'], 'requires_ack' => 1, 'file' => $this->pdf('vehiculos.pdf', 'v')])->assertSessionHasNoErrors();
        $doc = LibraryDocument::firstOrFail();

        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])
            ->assertCreated()->json('token');
        $api = fn () => $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
        $api()->getJson('/api/mobile/v1/profile')->assertOk()->assertJsonPath('data.library_pending', 1);
        $api()->getJson('/api/mobile/v1/library')->assertOk()->assertJsonPath('pending', 1)
            ->assertJsonPath('data.0.title', 'Política de uso de vehículos')->assertJsonPath('data.0.acknowledged', false);
        $api()->get("/api/mobile/v1/library/{$doc->id}/file")->assertOk();
        $api()->postJson("/api/mobile/v1/library/{$doc->id}/ack")->assertOk()->assertJsonPath('data.version', 1);
        $api()->getJson('/api/mobile/v1/library')->assertJsonPath('pending', 0)->assertJsonPath('data.0.acknowledged', true);
        $this->assertDatabaseHas('library_acknowledgments', ['library_document_id' => $doc->id, 'channel' => 'app']);
    }
}
