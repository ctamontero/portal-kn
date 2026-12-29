<?php

namespace App\Domain\Identity\Face;

/** 2.49 · Mensaje para la persona; $counts indica si cuenta como intento fallido (prueba de vida o rostro distinto). */
class FaceException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $counts = false, public readonly array $detail = [])
    {
        parent::__construct($message);
    }
}
