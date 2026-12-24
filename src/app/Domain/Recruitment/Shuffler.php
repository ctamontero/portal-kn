<?php

namespace App\Domain\Recruitment;

/**
 * 2.45 · Orden aleatorio de cada evaluación: las preguntas (dentro de su sección, todas mezcladas o en su orden) y las opciones.
 * Se guarda con la evaluación; la calificación siempre usa la clave original, así que el orden no cambia la nota.
 *
 * @return list<array{id: int|string, opts: list<string>}>
 */
class Shuffler
{
    public static function layout(array $d, ?\Random\Randomizer $rnd = null): array
    {
        $rnd ??= new \Random\Randomizer;
        $mode = $d['shuffle']['questions'] ?? 'section';
        $shuffleOptions = (bool) ($d['shuffle']['options'] ?? true);
        $items = collect($d['items']);
        if ($mode === 'all') {
            $ordered = $rnd->shuffleArray($items->all());
        } elseif ($mode === 'none') {
            $ordered = $items->all();
        } else {
            $ordered = [];
            foreach ($d['sections'] as $s) {
                $ordered = array_merge($ordered, $rnd->shuffleArray($items->where('section', $s['id'])->values()->all()));
            }
        }

        return array_map(function ($it) use ($rnd, $shuffleOptions) {
            $keys = array_column($it['options'], 'key');

            return ['id' => $it['id'], 'opts' => $shuffleOptions ? $rnd->shuffleArray($keys) : $keys];
        }, $ordered);
    }
}
