<?php

namespace App\Domain\Recruitment;

/**
 * 2.45 · Reglas de una definición de prueba (lo que guarda cada versión):
 *  - sections: [{id, name}]
 *  - items: [{id, section, text, critical, options: [{key, text, score}]}]  (id estable; la clave A–E es la original)
 *  - consistency_pairs: [[id, id], …]  · interpretation: {bands: [{min, label}], minimums: {sección: puntos}, note, consistency_gap}
 *  - time_limit_minutes · shuffle: {questions: section|all|none, options: bool}
 */
class Instrument
{
    /** @return list<string> errores (vacío = válida) */
    public static function validate(array $d): array
    {
        $e = [];
        $sections = collect($d['sections'] ?? []);
        if ($sections->isEmpty()) {
            $e[] = 'La prueba no tiene secciones.';
        }
        if ($sections->pluck('id')->duplicates()->isNotEmpty()) {
            $e[] = 'Hay secciones con la misma letra.';
        }
        $items = collect($d['items'] ?? []);
        if ($items->isEmpty()) {
            $e[] = 'La prueba no tiene preguntas.';
        }
        if ($items->pluck('id')->duplicates()->isNotEmpty()) {
            $e[] = 'Hay preguntas con el mismo número.';
        }
        $ids = $sections->pluck('id')->all();
        foreach ($items as $it) {
            $n = 'Pregunta '.($it['id'] ?? '?');
            if (! in_array($it['section'] ?? null, $ids, true)) {
                $e[] = $n.': la sección no existe.';
            }
            if (trim((string) ($it['text'] ?? '')) === '') {
                $e[] = $n.': falta el enunciado.';
            }
            $opts = collect($it['options'] ?? []);
            if ($opts->count() < 2) {
                $e[] = $n.': necesita al menos dos opciones.';
            }
            if ($opts->pluck('key')->duplicates()->isNotEmpty()) {
                $e[] = $n.': hay opciones repetidas.';
            }
            foreach ($opts as $o) {
                if (trim((string) ($o['text'] ?? '')) === '') {
                    $e[] = $n.': hay una opción sin texto.';
                }
                if (! is_numeric($o['score'] ?? null) || $o['score'] < 0) {
                    $e[] = $n.': cada opción necesita un puntaje de 0 o más.';
                }
            }
            if (! empty($it['unscored'])) {
                if ($opts->contains(fn ($o) => ($o['score'] ?? 0) > 0)) {
                    $e[] = $n.': es de estilo (no puntúa) y no puede dar puntos.';
                }
                if ($opts->contains(fn ($o) => ! in_array($o['style'] ?? null, Profile::STYLES, true))) {
                    $e[] = $n.': cada opción de estilo necesita su letra D, I, S o C.';
                }
            } elseif ($opts->isNotEmpty() && $opts->max('score') <= 0) {
                $e[] = $n.': ninguna opción da puntos.';
            }
        }
        $itemIds = $items->pluck('id')->all();
        foreach ($d['consistency_pairs'] ?? [] as $p) {
            if (count($p) !== 2 || ! in_array($p[0], $itemIds, true) || ! in_array($p[1], $itemIds, true)) {
                $e[] = 'Un par de consistencia usa preguntas que no existen.';
            }
        }
        foreach (array_keys($d['interpretation']['minimums'] ?? []) as $s) {
            if (! in_array($s, $ids, true)) {
                $e[] = 'Hay un mínimo para la sección '.$s.', que no existe.';
            }
        }
        $minutes = (int) ($d['time_limit_minutes'] ?? 0);
        if ($minutes < 5 || $minutes > 240) {
            $e[] = 'El tiempo debe estar entre 5 y 240 minutos.';
        }

        return array_values(array_unique($e));
    }

    /** @return array<string, float> puntos máximos por sección */
    public static function sectionMax(array $d): array
    {
        $max = [];
        foreach ($d['sections'] as $s) {
            $max[$s['id']] = 0.0;
        }
        foreach ($d['items'] as $it) {
            $max[$it['section']] = ($max[$it['section']] ?? 0) + (empty($it['unscored']) ? (float) collect($it['options'])->max('score') : 0.0);
        }

        return $max;
    }

    public static function totalMax(array $d): float
    {
        return array_sum(self::sectionMax($d));
    }

    /** @return array<int|string, array> preguntas por id */
    public static function itemsById(array $d): array
    {
        return collect($d['items'])->keyBy('id')->all();
    }

    /** Secciones que solo describen el estilo de trabajo (todas sus preguntas sin puntaje). */
    public static function styleSections(array $d): array
    {
        $items = collect($d['items']);

        return collect($d['sections'])->pluck('id')->filter(fn ($s) => $items->where('section', $s)->isNotEmpty()
            && $items->where('section', $s)->every(fn ($it) => ! empty($it['unscored'])))->values()->all();
    }

    /** La opción con más puntos (la «respuesta esperada» en negrita). */
    public static function bestKey(array $item): string
    {
        return (string) collect($item['options'])->sortByDesc('score')->first()['key'];
    }
}
