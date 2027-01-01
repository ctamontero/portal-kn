<?php

namespace Tests\Feature;

use App\Domain\Identity\Face\FaceEngine;
use App\Models\AccessLog;
use App\Models\Employee;
use App\Models\FaceProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Motor simulado: devuelve, en orden, los resultados que la prueba pone en cola. */
class QueueFaceEngine implements FaceEngine
{
    public array $queue = [];

    public function available(): bool
    {
        return true;
    }

    public function analyze(array $paths): array
    {
        return array_map(fn () => array_shift($this->queue), $paths);
    }
}

/** 2.49 · Acceso facial: registro con consentimiento, desafío con prueba de vida, bloqueo y contraseña cada 30 días. */
class FaceAuthTest extends TestCase
{
    use RefreshDatabase;

    private QueueFaceEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
        $this->engine = new QueueFaceEngine;
        $this->app->instance(FaceEngine::class, $this->engine);
        // Estas pruebas son del modo con 3 poses; el modo rápido (2.54) tiene la suya.
        config(['portalkn.face.mode' => 'poses']);
    }

    /** Vector unitario de 128 números para una «persona»; $noise lo cambia un poco (otra foto de la misma persona). */
    private function vec(int $person, float $noise = 0.0, int $seed = 1): array
    {
        mt_srand($person * 1000);
        $v = array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 128));
        if ($noise > 0) {
            mt_srand($person * 1000 + $seed);
            $v = array_map(fn ($x) => $x + $noise * mt_rand(-1000, 1000) / 1000, $v);
        }
        $n = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v)));

        return array_map(fn ($x) => $x / $n, $v);
    }

    private function frame(int $person, float $yaw = 0.0, float $noise = 0.25, int $seed = 1, array $extra = []): array
    {
        return array_merge(['ok' => true, 'faces' => 1, 'yaw' => $yaw, 'blur' => 120, 'brightness' => 130, 'face_ratio' => 0.3,
            'embedding' => $this->vec($person, $noise, $seed)], $extra);
    }

    private function photos(int $n = 3): array
    {
        return array_map(fn ($i) => UploadedFile::fake()->image("f{$i}.jpg", 300, 400), range(1, $n));
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id, 'password_login_at' => now()->subDay()])->save();

        return [$user->fresh(), $employee];
    }

    private function enrolled(int $person = 7): array
    {
        [$user, $employee] = $this->technician();
        $this->engine->queue = [$this->frame($person, 0.02, .2, 1), $this->frame($person, -0.05, .2, 2), $this->frame($person, 0.08, .2, 3)];
        $this->actingAs($this->userWithRoles('gerente'))
            ->post(route('people.employees.face.enroll', $employee), ['photos' => $this->photos(), 'consent' => 1])
            ->assertSessionHasNoErrors();
        auth()->logout();

        return [$user->fresh(), $employee];
    }

    /** Las 3 fotos del desafío según las poses pedidas; $turn = giro aplicado a cada lado. */
    private function answer(array $ch, int $person, float $turn = 0.35): void
    {
        $this->engine->queue = array_map(fn ($p, $i) => $this->frame($person,
            $p['pose'] === 'frente' ? 0.03 : ($p['pose'] === 'izquierda' ? $turn : -$turn), .3, 10 + $i), $ch['poses'], array_keys($ch['poses']));
    }

    public function test_enrollment_needs_consent_and_keeps_the_prints_encrypted(): void
    {
        [$user, $employee] = $this->technician();
        $boss = $this->userWithRoles('gerente');
        $this->engine->queue = [$this->frame(7), $this->frame(7), $this->frame(7)];
        $this->actingAs($boss)->post(route('people.employees.face.enroll', $employee), ['photos' => $this->photos()])
            ->assertSessionHasErrors('face');
        $this->assertDatabaseCount('face_profiles', 0);

        $this->engine->queue = [$this->frame(7, 0, .2, 1), $this->frame(7, 0, .2, 2), $this->frame(7, 0, .2, 3)];
        $this->actingAs($boss)->post(route('people.employees.face.enroll', $employee), ['photos' => $this->photos(), 'consent' => 1])
            ->assertSessionHasNoErrors();
        $p = FaceProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(3, $p->samples);
        $this->assertCount(3, $p->embeddings);
        $raw = \DB::table('face_profiles')->value('embeddings');
        $this->assertStringNotContainsString((string) round($p->embeddings[0][0], 4), $raw);   // cifrado en la base
        Storage::disk('local')->assertExists($p->photos[0]);
        $this->actingAs($boss)->get(route('people.employees.show', $employee))->assertOk()->assertSee('Acceso facial')->assertSee('Activo');

        // un técnico no puede registrar rostros
        $this->actingAs($user)->post(route('people.employees.face.enroll', $employee), ['photos' => $this->photos(), 'consent' => 1])->assertForbidden();
    }

    public function test_enrollment_rejects_mixed_people_and_a_face_already_used_by_another_user(): void
    {
        [, $employee] = $this->technician();
        $boss = $this->userWithRoles('gerente');
        $this->engine->queue = [$this->frame(7), $this->frame(8), $this->frame(7)];
        $this->actingAs($boss)->post(route('people.employees.face.enroll', $employee), ['photos' => $this->photos(), 'consent' => 1])
            ->assertSessionHasErrors(['face' => 'Las fotos no parecen de la misma persona (o alguna está borrosa). Repita las fotos con buena luz.']);

        [$first] = $this->enrolled(9);
        $this->engine->queue = [$this->frame(9, 0, .2, 4), $this->frame(9, 0, .2, 5), $this->frame(9, 0, .2, 6)];
        $this->actingAs($boss)->post(route('people.employees.face.enroll', $employee), ['photos' => $this->photos(), 'consent' => 1])
            ->assertSessionHasErrors('face');
        $this->assertStringContainsString($first->username, session('errors')->first('face'));
    }

    public function test_web_login_with_the_right_face_and_turns(): void
    {
        [$user] = $this->enrolled();
        $ch = $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertOk()->json();
        $this->assertSame('frente', $ch['poses'][0]['pose']);
        $this->assertEqualsCanonicalizing(['izquierda', 'derecha'], [$ch['poses'][1]['pose'], $ch['poses'][2]['pose']]);
        $this->answer($ch, 7);
        $this->post(route('login.face.attempt'), ['username' => $user->username, 'challenge' => $ch['challenge'], 'frames' => $this->photos()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('access_logs', ['user_id' => $user->id, 'event' => AccessLog::FACE_LOGIN]);

        // el desafío es de un solo uso
        auth()->logout();
        $this->answer($ch, 7);
        $this->post(route('login.face.attempt'), ['username' => $user->username, 'challenge' => $ch['challenge'], 'frames' => $this->photos()], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'El desafío venció o no es válido. Vuelva a empezar.');
        $this->assertGuest();
    }

    public function test_a_photo_without_turns_or_another_face_fails_and_three_failures_lock_until_password(): void
    {
        [$user] = $this->enrolled();
        $attempt = function (callable $answer) use ($user) {
            $ch = $this->postJson(route('login.face.challenge'), ['username' => $user->username])->json();
            $answer($ch);

            return $this->post(route('login.face.attempt'), ['username' => $user->username, 'challenge' => $ch['challenge'], 'frames' => $this->photos()], ['Accept' => 'application/json']);
        };
        // foto impresa: siempre de frente
        $attempt(fn ($ch) => $this->answer($ch, 7, 0.02))->assertStatus(422)->assertJsonFragment(['locked' => false]);
        // otra persona que sí gira
        $attempt(fn ($ch) => $this->answer($ch, 8))->assertStatus(422)->assertJsonPath('message', 'El rostro no coincide con el registrado.');
        // giros hacia el mismo lado
        $attempt(fn ($ch) => $this->engine->queue = [$this->frame(7, 0.0), $this->frame(7, 0.4), $this->frame(7, 0.4)])
            ->assertStatus(422)->assertJsonFragment(['locked' => true]);
        $this->assertGuest();
        $this->assertSame(3, AccessLog::where('event', AccessLog::FACE_FAILED)->count());
        $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertStatus(422)
            ->assertJsonPath('message', 'El acceso facial se bloqueó tras 3 intentos fallidos. Entre con su contraseña para reactivarlo.');

        // entrar con contraseña lo reactiva
        $this->post(route('login.attempt'), ['username' => $user->username, 'password' => self::PASSWORD]);
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->faceProfile()->first()->locked_at);
    }

    public function test_password_is_required_every_30_days_and_for_temporary_passwords(): void
    {
        [$user] = $this->enrolled();
        $user->forceFill(['password_login_at' => now()->subDays(31)])->save();
        $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertStatus(422)
            ->assertJsonPath('message', 'Por seguridad, entre con su contraseña (se pide cada 30 días). Después podrá volver a entrar con su rostro.');
        $user->forceFill(['password_login_at' => now(), 'must_change_password' => true])->save();
        $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertStatus(422);
        $nobody = $this->userWithRoles('tecnico');
        $this->postJson(route('login.face.challenge'), ['username' => $nobody->username])->assertStatus(422)
            ->assertJsonPath('message', 'Este usuario no tiene el acceso facial activado. Entre con su contraseña.');
    }

    public function test_app_login_with_the_face_returns_a_token(): void
    {
        [$user] = $this->enrolled();
        $ch = $this->postJson('/api/mobile/v1/face/challenge', ['username' => $user->username])->assertOk()->json();
        $this->answer($ch, 7);
        $token = $this->post('/api/mobile/v1/face/login', ['username' => $user->username, 'challenge' => $ch['challenge'], 'frames' => $this->photos(),
            'device_name' => 'Samsung A15', 'app_version' => '1.10.0'], ['Accept' => 'application/json'])->assertCreated()->json('token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->getJson('/api/mobile/v1/me')->assertOk();
    }

    public function test_office_can_unlock_disable_and_remove_and_termination_erases_the_face(): void
    {
        [$user, $employee] = $this->enrolled();
        $boss = $this->userWithRoles('gerente');
        $this->actingAs($boss)->put(route('people.employees.face.update', $employee), ['action' => 'desactivar'])->assertRedirect();
        auth()->logout();
        $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertStatus(422);
        $path = $user->faceProfile->photos[0];
        app(\App\Domain\People\EmployeeService::class)->changeStatus($boss, $employee->fresh(), 'terminated', 'Renuncia', now()->toDateString());
        $this->assertDatabaseCount('face_profiles', 0);
        Storage::disk('local')->assertMissing($path);
    }
    public function test_quick_mode_one_front_photo_enters_fast_and_another_face_fails(): void
    {
        [$user] = $this->enrolled();
        config(['portalkn.face.mode' => 'rapido']);
        $ch = $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertOk()
            ->assertJsonPath('mode', 'rapido')->assertJsonCount(1, 'poses')->json();
        $this->assertSame('frente', $ch['poses'][0]['pose']);

        // Otra cara: no entra y cuenta como intento fallido.
        $this->engine->queue = [$this->frame(8, 0.02)];
        $this->post(route('login.face.attempt'), ['username' => $user->username, 'challenge' => $ch['challenge'], 'frames' => $this->photos(1)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'El rostro no coincide con el registrado.');
        $this->assertGuest();
        $this->assertSame(1, $user->faceProfile()->first()->failures);

        // La persona registrada, de frente: una sola foto basta.
        $ch = $this->postJson(route('login.face.challenge'), ['username' => $user->username])->assertOk()->json();
        $this->engine->queue = [$this->frame(7, 0.03)];
        $this->post(route('login.face.attempt'), ['username' => $user->username, 'challenge' => $ch['challenge'], 'frames' => $this->photos(1)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, $user->faceProfile()->first()->failures);
    }

}
