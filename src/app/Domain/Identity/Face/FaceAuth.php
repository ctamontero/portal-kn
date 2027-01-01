<?php

namespace App\Domain\Identity\Face;

use App\Models\FaceProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 2.49 · Acceso facial (acceso rápido; la contraseña sigue existiendo).
 *  - Registro: la oficina toma de 3 a 6 fotos de frente con el consentimiento firmado del empleado.
 *  - Entrada (2.54, modo rápido por defecto): una sola foto de frente, con un parecido mayor al registrado.
 *    Modo «poses» (PORTALKN_FACE_MODE=poses): 3 poses en orden al azar (de frente y girando a cada lado) = prueba de vida.
 *  - Se pide la contraseña: la primera vez, cada 30 días y tras 3 intentos fallidos (queda bloqueado hasta entrar con contraseña).
 */
class FaceAuth
{
    public const POSES = ['frente' => 'Mire de frente a la cámara', 'izquierda' => 'Gire un poco la cabeza a su izquierda', 'derecha' => 'Gire un poco la cabeza a su derecha'];

    private const FRONT_MAX_YAW = 0.18;
    private const TURN_MIN_YAW = 0.22;
    private const ENROLL_MAX_YAW = 0.25;

    public function __construct(private readonly FaceEngine $engine)
    {
    }

    /* ------------------------------------------------------------------ registro */

    /** @param  UploadedFile[]  $photos */
    public function enroll(User $user, array $photos, User $by, bool $consent): FaceProfile
    {
        if (! $consent) {
            throw new FaceException('Falta el consentimiento firmado del empleado para usar su rostro (imprímalo, que lo firme y márquelo).');
        }
        if (count($photos) < 3 || count($photos) > 6) {
            throw new FaceException('Tome de 3 a 6 fotos de frente.');
        }
        $frames = $this->engine->analyze(array_map(fn (UploadedFile $f) => $f->getRealPath(), $photos));
        $embs = [];
        foreach ($frames as $i => $fr) {
            $n = $i + 1;
            $this->quality($fr, "Foto {$n}: ");
            if (abs((float) $fr['yaw']) > self::ENROLL_MAX_YAW) {
                throw new FaceException("Foto {$n}: debe mirar de frente a la cámara.");
            }
            $embs[] = $fr['embedding'];
        }
        for ($i = 0; $i < count($embs); $i++) {
            for ($j = $i + 1; $j < count($embs); $j++) {
                if (self::cos($embs[$i], $embs[$j]) < 0.45) {
                    throw new FaceException('Las fotos no parecen de la misma persona (o alguna está borrosa). Repita las fotos con buena luz.');
                }
            }
        }
        foreach (FaceProfile::with('user')->where('user_id', '!=', $user->id)->get() as $other) {
            if ($this->best($embs[0], $other->embeddings) >= 0.60) {
                throw new FaceException('Ese rostro ya está registrado para otro usuario ('.$other->user?->username.'). Revise antes de continuar.');
            }
        }
        $old = FaceProfile::where('user_id', $user->id)->first();
        if ($old) {
            Storage::disk('local')->delete($old->photos ?? []);
        }
        $dir = 'face/'.$user->id;
        $paths = [];
        foreach ($photos as $i => $f) {
            $paths[] = $f->storeAs($dir, 'registro-'.($i + 1).'-'.Str::random(8).'.jpg', 'local');
        }

        return FaceProfile::updateOrCreate(['user_id' => $user->id], [
            'embeddings' => $embs, 'photos' => $paths, 'samples' => count($embs),
            'consent_signed_at' => now(), 'consent_recorded_by' => $by->id, 'enrolled_by' => $by->id,
            'enabled' => true, 'failures' => 0, 'locked_at' => null,
        ]);
    }

    public function remove(FaceProfile $profile): void
    {
        Storage::disk('local')->delete($profile->photos ?? []);
        $profile->delete();
    }

    /* ------------------------------------------------------------------ entrada */

    /** Razón por la que no puede entrar con la cara (null = puede). */
    public function blocker(?User $user): ?string
    {
        $p = $user?->faceProfile;
        if (! $user || ! $user->is_active || ! $p || ! $p->enabled) {
            return 'Este usuario no tiene el acceso facial activado. Entre con su contraseña.';
        }
        if (! $this->engine->available()) {
            return 'El acceso facial no está disponible en el servidor. Entre con su contraseña.';
        }
        if ($p->isLocked()) {
            return 'El acceso facial se bloqueó tras '.config('portalkn.face.max_failures').' intentos fallidos. Entre con su contraseña para reactivarlo.';
        }
        if ($user->must_change_password) {
            return 'Debe cambiar su contraseña temporal antes de usar el acceso facial.';
        }
        $days = (int) config('portalkn.face.password_days', 30);
        if (! $user->password_login_at || $user->password_login_at->lt(now()->subDays($days))) {
            return "Por seguridad, entre con su contraseña (se pide cada {$days} días). Después podrá volver a entrar con su rostro.";
        }

        return null;
    }

    public static function quick(): bool
    {
        return config('portalkn.face.mode', 'rapido') !== 'poses';
    }

    /**
     * Desafío de un solo uso, vence en 2 minutos. 2.54 · Modo rápido: una sola foto de frente.
     * Modo «poses»: 3 poses (de frente y los dos giros en orden al azar).
     */
    public function challenge(User $user): array
    {
        $turns = ['izquierda', 'derecha'];
        shuffle($turns);
        $poses = self::quick() ? ['frente'] : array_merge(['frente'], $turns);
        $id = Str::random(40);
        Cache::put('face-ch:'.$id, ['user' => $user->id, 'poses' => $poses], now()->addMinutes(2));

        return ['challenge' => $id, 'mode' => self::quick() ? 'rapido' : 'poses',
            'poses' => array_map(fn ($p) => ['pose' => $p, 'text' => self::POSES[$p]], $poses), 'expires_in' => 120];
    }

    /**
     * Verifica las 3 fotos del desafío. Devuelve los puntajes; lanza FaceException si no pasa.
     *
     * @param  UploadedFile[]  $frames
     */
    public function verify(User $user, string $challenge, array $frames): array
    {
        $ch = Cache::pull('face-ch:'.$challenge);
        if (! $ch || (int) $ch['user'] !== $user->id) {
            throw new FaceException('El desafío venció o no es válido. Vuelva a empezar.');
        }
        if ($why = $this->blocker($user)) {
            throw new FaceException($why);
        }
        if (count($frames) !== count($ch['poses'])) {
            throw new FaceException('Faltan fotos del desafío. Vuelva a empezar.');
        }
        $res = $this->engine->analyze(array_map(fn (UploadedFile $f) => $f->getRealPath(), $frames));
        foreach ($res as $i => $fr) {
            $this->quality($fr, '');
        }
        $profile = $user->faceProfile;
        $yaw = array_map(fn ($fr) => (float) $fr['yaw'], $res);
        if (count($ch['poses']) === 1) {
            // 2.54 · Modo rápido: una foto de frente que se parezca más al rostro registrado.
            $score = round($this->best($res[0]['embedding'], $profile->embeddings), 3);
            $detail = ['yaw' => $yaw, 'scores' => [$score], 'mode' => 'rapido'];
            if (abs($yaw[0]) > self::ENROLL_MAX_YAW) {
                throw new FaceException('Mire de frente a la cámara.', false, $detail);
            }
            if ($score < (float) config('portalkn.face.quick_threshold', 0.48)) {
                $this->fail($profile);
                throw new FaceException('El rostro no coincide con el registrado.', true, $detail);
            }
            $profile->forceFill(['failures' => 0, 'last_used_at' => now()])->save();

            return $detail;
        }
        $front = array_search('frente', $ch['poses'], true);
        $turnIdx = array_values(array_diff(array_keys($ch['poses']), [$front]));
        // prueba de vida: de frente, y dos giros claros hacia lados opuestos (una foto impresa no puede girar)
        $alive = abs($yaw[$front]) <= self::FRONT_MAX_YAW
            && abs($yaw[$turnIdx[0]]) >= self::TURN_MIN_YAW && abs($yaw[$turnIdx[1]]) >= self::TURN_MIN_YAW
            && ($yaw[$turnIdx[0]] <=> 0) === -($yaw[$turnIdx[1]] <=> 0);
        $scores = array_map(fn ($fr) => round($this->best($fr['embedding'], $profile->embeddings), 3), $res);
        $same = min(self::cos($res[$front]['embedding'], $res[$turnIdx[0]]['embedding']), self::cos($res[$front]['embedding'], $res[$turnIdx[1]]['embedding']));
        $detail = ['yaw' => $yaw, 'scores' => $scores, 'same' => round($same, 3), 'alive' => $alive];
        if (! $alive) {
            $this->fail($profile);
            throw new FaceException('No se completaron los giros de la cabeza. Siga las indicaciones: de frente y luego girando a cada lado.', true, $detail);
        }
        $ok = $scores[$front] >= (float) config('portalkn.face.threshold')
            && $scores[$turnIdx[0]] >= (float) config('portalkn.face.turn_threshold')
            && $scores[$turnIdx[1]] >= (float) config('portalkn.face.turn_threshold')
            && $same >= 0.30;
        if (! $ok) {
            $this->fail($profile);
            throw new FaceException('El rostro no coincide con el registrado.', true, $detail);
        }
        $profile->forceFill(['failures' => 0, 'last_used_at' => now()])->save();

        return $detail;
    }

    /** Al entrar con contraseña se reactiva el acceso facial bloqueado. */
    public static function passwordLogin(User $user): void
    {
        $user->forceFill(['password_login_at' => now()])->save();
        FaceProfile::where('user_id', $user->id)->whereNotNull('locked_at')->update(['locked_at' => null, 'failures' => 0]);
    }

    private function fail(FaceProfile $p): void
    {
        $p->failures++;
        if ($p->failures >= (int) config('portalkn.face.max_failures', 3)) {
            $p->locked_at = now();
        }
        $p->save();
    }

    private function quality(array $fr, string $prefix): void
    {
        if (! ($fr['ok'] ?? false)) {
            throw new FaceException($prefix.(($fr['error'] ?? '') === 'sin_cara' ? 'No se ve ninguna cara. Póngase de frente, con buena luz.' : 'No se pudo leer la foto.'));
        }
        if (($fr['faces'] ?? 1) > 1) {
            throw new FaceException($prefix.'Hay más de una cara en la foto. Debe aparecer solo usted.');
        }
        if (($fr['face_ratio'] ?? 1) < 0.12) {
            throw new FaceException($prefix.'La cara se ve muy pequeña. Acérquese a la cámara.');
        }
        if (($fr['brightness'] ?? 128) < 45) {
            throw new FaceException($prefix.'La foto está muy oscura. Busque más luz.');
        }
        if (($fr['blur'] ?? 100) < 15) {
            throw new FaceException($prefix.'La foto salió borrosa. Quédese quieto un momento.');
        }
    }

    private function best(array $emb, array $list): float
    {
        $b = -1.0;
        foreach ($list as $e) {
            $b = max($b, self::cos($emb, $e));
        }

        return $b;
    }

    public static function cos(array $a, array $b): float
    {
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        foreach ($a as $i => $v) {
            $w = (float) ($b[$i] ?? 0);
            $dot += $v * $w; $na += $v * $v; $nb += $w * $w;
        }

        return ($na > 0 && $nb > 0) ? $dot / sqrt($na * $nb) : 0.0;
    }
}
