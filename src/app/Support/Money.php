<?php

namespace App\Support;

/**
 * 2.25.1 · Montos escritos como se escriben a mano: «40,700», «40, 700», «RD$ 1,234.50», «1.234,50» o «150,5».
 * La coma con grupos de 3 cifras es de miles; con 1 o 2 cifras al final, es el decimal.
 */
class Money
{
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $v = preg_replace('/\s+|\x{00A0}|RD\$|US\$|\$/iu', '', $value);
        if ($v === '' || $v === null) {
            return null;
        }
        $hasComma = str_contains($v, ',');
        $hasDot = str_contains($v, '.');
        if ($hasComma && $hasDot) {
            // el último separador es el decimal: 1,234.50 o 1.234,50
            $v = strrpos($v, ',') > strrpos($v, '.') ? str_replace(',', '.', str_replace('.', '', $v)) : str_replace(',', '', $v);
        } elseif ($hasComma) {
            $parts = explode(',', $v);
            $tail = array_slice($parts, 1);
            $thousands = $tail && count(array_filter($tail, fn ($p) => preg_match('/^\d{3}$/', $p))) === count($tail);
            if ($thousands) {
                $v = implode('', $parts);
            } elseif (count($parts) === 2 && preg_match('/^\d{1,2}$/', $parts[1])) {
                $v = $parts[0].'.'.$parts[1];
            }
        } elseif ($hasDot && substr_count($v, '.') > 1) {
            $v = str_replace('.', '', $v);   // 1.234.567
        }

        return $v;
    }

    /** Normaliza los campos de monto de la petición (antes de validar). */
    public static function normalizeRequest(\Illuminate\Http\Request $request, array $keys): void
    {
        $fixed = [];
        foreach ($keys as $k) {
            if ($request->has($k)) {
                $fixed[$k] = self::normalize($request->input($k));
            }
        }
        $request->merge($fixed);
    }
}
