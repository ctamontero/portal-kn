<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LibraryDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/** 2.24 · KB: guías paso a paso con imágenes y video, secciones, por puesto, paquete de contenido y app. */
class KbTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    private function png(string $name = 'paso.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    public function test_guide_with_steps_images_video_and_audience(): void
    {
        $manager = $this->userWithRoles('gerente');
        $tech = $this->userWithRoles('tecnico');
        $office = $this->userWithRoles('secretaria');

        $this->actingAs($tech)->get(route('kb.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('kb.store'), [
            'title' => 'Instalación FTTH paso a paso', 'code' => 'kb-ins-01', 'section' => 'instalaciones', 'duration' => '90 minutos',
            'summary' => 'Cómo dejar un servicio FTTH medido y aceptado.', 'tools' => "Medidor de potencia\nVFL",
            'checklist' => "Foto del antes\nLectura en la roseta", 'mistakes' => 'Potencia baja | Limpie el conector y mida otra vez',
            'audience' => 'roles', 'roles' => ['tecnico'], 'requires_ack' => 0,
            'steps' => [['title' => 'Presentarse', 'text' => 'Uniforme e identificación'], ['title' => 'Medir en la NAP', 'text' => 'Antes de tender', 'warning' => 'No mire el haz'], ['title' => '', 'text' => '']],
            'step_images' => [1 => $this->png()],
            'video' => UploadedFile::fake()->create('instalacion.mp4', 2048, 'video/mp4'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $doc = LibraryDocument::where('code', 'KB-INS-01')->firstOrFail();
        $this->assertTrue($doc->isGuide());
        $this->assertSame(1, $doc->version);
        $this->assertCount(2, $doc->steps());
        $this->assertNotNull($doc->steps()[1]['image']);
        $this->assertEquals([['problem' => 'Potencia baja', 'fix' => 'Limpie el conector y mida otra vez']], $doc->body['mistakes']);
        Storage::disk('local')->assertExists($doc->video_path);

        // El técnico la ve en su sección; la secretaria no
        $this->actingAs($tech)->get(route('kb.index'))->assertOk()->assertSee('Instalaciones')->assertSee('Instalación FTTH paso a paso');
        $this->actingAs($tech)->get(route('kb.section', 'instalaciones'))->assertOk()->assertSee('Guía · 2 pasos')->assertSee('Video');
        $this->actingAs($tech)->get(route('kb.guide', $doc))->assertOk()->assertSee('Medir en la NAP')->assertSee('No mire el haz')
            ->assertSee('Lectura en la roseta')->assertSee('Limpie el conector');
        $this->actingAs($tech)->get(route('kb.video', $doc))->assertOk();
        $this->actingAs($tech)->get(route('kb.asset', [$doc, $doc->steps()[1]['image']]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($office)->get(route('kb.guide', $doc))->assertNotFound();
        $this->actingAs($office)->get(route('kb.video', $doc))->assertNotFound();
        $this->actingAs($tech)->get(route('kb.index', ['q' => 'roseta']))->assertOk()->assertSee('Instalación FTTH paso a paso');
        // Desde la Biblioteca, la guía abre en el KB
        $this->actingAs($tech)->get(route('library.show', $doc))->assertRedirect(route('kb.guide', $doc));

        // Editar: versión nueva, se conserva la imagen y se quita el video
        $this->actingAs($manager)->put(route('kb.update', $doc), [
            'title' => 'Instalación FTTH paso a paso', 'code' => 'KB-INS-01', 'section' => 'instalaciones', 'audience' => 'all',
            'steps' => [['title' => 'Medir en la NAP', 'text' => 'Antes de tender', 'image' => $doc->steps()[1]['image']]], 'remove_video' => 1,
        ])->assertSessionHasNoErrors();
        $doc->refresh();
        $this->assertSame(2, $doc->version);
        $this->assertNull($doc->video_path);
        $this->assertNotNull($doc->steps()[0]['image']);
        $this->actingAs($office)->get(route('kb.guide', $doc))->assertOk();

        // Sin pasos no se publica; imagen que no es imagen, tampoco
        $this->actingAs($manager)->post(route('kb.store'), ['title' => 'Vacía', 'section' => 'onu', 'audience' => 'all', 'steps' => [['title' => '']]])
            ->assertSessionHasErrors('title');
        $this->actingAs($manager)->post(route('kb.store'), ['title' => 'Mala', 'section' => 'onu', 'audience' => 'all', 'steps' => [['title' => 'A']],
            'step_images' => [UploadedFile::fake()->createWithContent('x.exe', 'MZ no es imagen')]])->assertSessionHasErrors('title');
        $this->assertDatabaseHas('audit_logs', ['action' => 'library.guide_created']);
    }

    public function test_policy_ack_classify_document_and_app(): void
    {
        $manager = $this->userWithRoles('gerente');
        $employee = Employee::factory()->create();
        $tech = $this->userWithRoles('tecnico');
        $tech->forceFill(['employee_id' => $employee->id])->save();

        $this->actingAs($manager)->post(route('kb.store'), ['title' => 'Política de información confidencial', 'code' => 'POL-03', 'section' => 'politicas',
            'audience' => 'all', 'requires_ack' => 1, 'steps' => [['title' => 'Qué es confidencial', 'text' => 'Datos de clientes, claves, IP de gestión'], ['title' => 'Cómo se comparte', 'text' => 'Solo por canales de la empresa']],
            'step_images' => [0 => $this->png('a.png')]])->assertSessionHasNoErrors();
        $pol = LibraryDocument::where('code', 'POL-03')->firstOrFail();

        // Un PDF de la Biblioteca entra a «Manuales»
        $this->actingAs($manager)->post(route('library.store'), ['title' => 'Manual Técnico Junior', 'category' => 'Manuales', 'audience' => 'roles', 'roles' => ['tecnico'],
            'file' => UploadedFile::fake()->createWithContent('junior.pdf', '%PDF-1.4 junior')])->assertSessionHasNoErrors();
        $manual = LibraryDocument::where('title', 'Manual Técnico Junior')->firstOrFail();
        $this->actingAs($manager)->put(route('kb.classify', $manual), ['section' => 'manuales', 'sort' => 2])->assertSessionHasNoErrors();
        $this->actingAs($tech)->get(route('kb.section', 'manuales'))->assertOk()->assertSee('Manual Técnico Junior');

        $this->actingAs($tech)->get(route('kb.guide', $pol))->assertOk()->assertSee('Leí y acepto');
        $this->actingAs($tech)->post(route('library.ack', $pol))->assertSessionHasNoErrors();
        $this->actingAs($tech)->get(route('kb.guide', $pol))->assertSee('Leído y aceptado');

        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'G6'])
            ->assertCreated()->json('token');
        $api = fn () => $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
        $res = $api()->getJson('/api/mobile/v1/library')->assertOk()->assertJsonPath('sections.0.key', 'onu');
        $g = collect($res->json('data'))->firstWhere('code', 'POL-03');
        $this->assertSame('guide', $g['kind']);
        $this->assertSame('politicas', $g['section']);
        $this->assertTrue($g['acknowledged']);
        $asset = $g['body']['steps'][0]['image'];
        $api()->get("/api/mobile/v1/library/{$pol->id}/asset/{$asset}")->assertOk();
        $api()->get("/api/mobile/v1/library/{$pol->id}/video")->assertNotFound();
        $this->assertSame('manuales', collect($res->json('data'))->firstWhere('id', $manual->id)['section']);
    }

    public function test_import_package_is_idempotent(): void
    {
        $manager = $this->userWithRoles('gerente');
        $this->userWithRoles('superusuario'); // firma las cargas desde la consola
        $dir = sys_get_temp_dir().'/kbpkg-'.uniqid();
        mkdir($dir.'/img', 0777, true);
        file_put_contents($dir.'/img/d.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="#071a42"/></svg>');
        file_put_contents($dir.'/manual.pdf', '%PDF-1.4 manual');
        file_put_contents($dir.'/kb.json', json_encode(['items' => [
            ['code' => 'KB-ONU-01', 'kind' => 'guide', 'section' => 'onu', 'title' => 'Alta de ONU', 'roles' => ['tecnico'],
                'steps' => [['title' => 'Serial', 'text' => 'Leer la etiqueta', 'image' => 'img/d.svg']], 'checklist' => ['Serial anotado']],
            ['code' => 'MAN-JUN', 'kind' => 'file', 'section' => 'manuales', 'title' => 'Manual Junior', 'roles' => ['tecnico'], 'file' => 'manual.pdf'],
        ]]));
        $zip = new ZipArchive();
        $zip->open($dir.'.zip', ZipArchive::CREATE);
        foreach (['kb.json', 'img/d.svg', 'manual.pdf'] as $f) {
            $zip->addFile($dir.'/'.$f, $f);
        }
        $zip->close();

        $this->actingAs($manager)->post(route('kb.import'), ['package' => new UploadedFile($dir.'.zip', 'kb.zip', 'application/zip', null, true)])
            ->assertSessionHas('status', fn ($s) => str_contains($s, '2 nuevos'));
        $onu = LibraryDocument::where('code', 'KB-ONU-01')->firstOrFail();
        $this->assertSame('image/svg+xml', $onu->assets()->first()->mime);
        $this->assertSame(['tecnico'], $onu->roles);
        $this->assertSame('manuales', LibraryDocument::where('code', 'MAN-JUN')->value('section'));
        $this->actingAs($manager)->get(route('kb.asset', [$onu, $onu->assets()->first()]))->assertOk()
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");

        // Otra vez: no duplica ni pisa lo editado
        $this->artisan('portalkn:kb-importar', ['zip' => $dir.'.zip'])->assertSuccessful();
        $this->assertSame(1, LibraryDocument::where('code', 'KB-ONU-01')->count());
        $this->assertSame(1, $onu->fresh()->version);
    }
}
