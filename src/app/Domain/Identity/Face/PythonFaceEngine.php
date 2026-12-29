<?php

namespace App\Domain\Identity\Face;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/** 2.49 · Llama a /opt/portal-kn-face/kn_face.py (OpenCV YuNet + SFace) en un proceso aparte. */
class PythonFaceEngine implements FaceEngine
{
    public function available(): bool
    {
        return is_executable((string) config('portalkn.face.python')) && is_file((string) config('portalkn.face.script'));
    }

    public function analyze(array $paths): array
    {
        if (! $this->available()) {
            throw new FaceException('El acceso facial no está instalado en el servidor. Entre con su contraseña.');
        }
        $p = new Process(array_merge([config('portalkn.face.python'), config('portalkn.face.script'), 'analyze'], $paths));
        $p->setTimeout(40);
        $p->run();
        $res = json_decode(trim($p->getOutput()), true);
        if (! is_array($res) || ! ($res['ok'] ?? false) || ! is_array($res['frames'] ?? null)) {
            Log::warning('Motor facial: '.mb_substr($p->getOutput().' '.$p->getErrorOutput(), 0, 600));
            throw new FaceException('No se pudo analizar la foto en este momento. Intente de nuevo o entre con su contraseña.');
        }

        return $res['frames'];
    }
}
