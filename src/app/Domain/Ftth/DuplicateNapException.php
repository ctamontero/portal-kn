<?php

namespace App\Domain\Ftth;

use App\Domain\Identity\AccessControlException;

/** 2.38 · El técnico quiere agregar una NAP nueva y ya hay una registrada a menos de 30 m: ¿es la misma? */
class DuplicateNapException extends AccessControlException
{
    /** @param list<array<string, mixed>> $candidates */
    public function __construct(public readonly array $candidates)
    {
        parent::__construct('Ya hay una NAP registrada a menos de '.FtthReports::DUPLICATE_M.' m: '.($candidates[0]['label'] ?? '').'. ¿Es esa misma? Si es otra caja, confirme que es nueva.');
    }
}
