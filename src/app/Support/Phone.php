<?php

namespace App\Support;

/** Teléfonos de clientes: enlace para llamar y para abrir WhatsApp (números de RD: 809/829/849 → +1). */
class Phone
{
    public static function digits(?string $phone): string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($d) === 10 && in_array(substr($d, 0, 3), ['809', '829', '849'], true)) {
            $d = '1'.$d;
        }

        return $d;
    }

    public static function tel(?string $phone): ?string
    {
        $d = self::digits($phone);

        return strlen($d) >= 7 ? 'tel:'.(strlen($d) === 11 && $d[0] === '1' ? '+'.$d : $d) : null;
    }

    public static function whatsapp(?string $phone): ?string
    {
        $d = self::digits($phone);

        return strlen($d) >= 10 ? 'https://wa.me/'.$d : null;
    }
}
