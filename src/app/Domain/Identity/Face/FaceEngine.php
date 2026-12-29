<?php

namespace App\Domain\Identity\Face;

/**
 * 2.49 · Motor que analiza fotos de la cara. Por cada foto devuelve:
 * ok, faces, error (sin_cara|imagen), yaw (giro: 0 = de frente), blur, brightness, face_ratio y embedding (128 números normalizados).
 */
interface FaceEngine
{
    /** @param  string[]  $paths  @return array<int, array<string, mixed>> */
    public function analyze(array $paths): array;

    public function available(): bool;
}
