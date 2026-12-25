<?php

namespace App\Domain\Recruitment;

/**
 * 2.45 · Calificación automática, idéntica al lector anterior de la evaluación de Kamsys: en blanco o marcas múltiples = 0; respuesta crítica en 0
 * se señala; pares de consistencia que difieren en 1.5 o más se señalan; banda por puntaje total; mínimos por sección.
 */
class Grader
{
    /** @param array<int|string, string> $answers id => clave original | '' | MULTI */
    public static function grade(array $d, array $answers): array
    {
        $sections = [];
        $styleOnly = Instrument::styleSections($d);
        foreach ($d['sections'] as $s) {
            if (! in_array($s['id'], $styleOnly, true)) {
                $sections[$s['id']] = 0.0;
            }
        }
        $items = [];
        $blanks = $multi = $criticalZero = [];
        $style = ['D' => 0, 'I' => 0, 'S' => 0, 'C' => 0];
        $styleAnswered = $styleTotal = 0;
        foreach ($d['items'] as $it) {
            $id = $it['id'];
            $a = (string) ($answers[$id] ?? $answers[(string) $id] ?? '');
            $opt = $a !== '' && $a !== 'MULTI' ? collect($it['options'])->firstWhere('key', $a) : null;
            if (! empty($it['unscored'])) {
                // 2.46 · estilo de trabajo: no puntúa, cuenta la letra de la opción elegida
                $styleTotal++;
                if ($opt && isset($style[$opt['style'] ?? ''])) {
                    $style[$opt['style']]++;
                    $styleAnswered++;
                }
                continue;
            }
            $score = $opt ? (float) $opt['score'] : 0.0;
            if ($a === '') {
                $blanks[] = $id;
            } elseif ($a === 'MULTI') {
                $multi[] = $id;
            }
            $sections[$it['section']] = ($sections[$it['section']] ?? 0) + $score;
            $items[$id] = $score;
            if (! empty($it['critical']) && $score == 0) {
                $criticalZero[] = $id;
            }
        }
        $total = round(array_sum($sections), 2);
        $bands = collect($d['interpretation']['bands'] ?? [])->sortByDesc('min')->values();
        $band = $bands->first(fn ($b) => $total >= (float) $b['min']);
        $bandIndex = $band ? $bands->search($band) : null;
        $gap = (float) ($d['interpretation']['consistency_gap'] ?? 1.5);
        $inconsistent = [];
        foreach ($d['consistency_pairs'] ?? [] as [$x, $y]) {
            if (abs(($items[$x] ?? 0) - ($items[$y] ?? 0)) >= $gap) {
                $inconsistent[] = [$x, $y];
            }
        }
        $max = Instrument::sectionMax($d);
        $controls = [];
        foreach ($d['interpretation']['minimums'] ?? [] as $s => $min) {
            $controls[$s] = ['min' => (float) $min, 'score' => $sections[$s] ?? 0.0, 'ok' => ($sections[$s] ?? 0) >= (float) $min];
        }

        return [
            'total' => $total,
            'max' => Instrument::totalMax($d),
            'sections' => collect($sections)->map(fn ($v, $k) => ['score' => round($v, 2), 'max' => $max[$k] ?? 0])->all(),
            'band' => $band['label'] ?? '',
            'band_level' => $bandIndex === null ? null : $bandIndex,   // 0 = la mejor banda
            'bands_count' => $bands->count(),
            'blanks' => $blanks,
            'multi' => $multi,
            'critical_zero' => $criticalZero,
            'inconsistent' => $inconsistent,
            'controls' => $controls,
            'items' => $items,
            'note' => $d['interpretation']['note'] ?? null,
            'style' => $styleTotal > 0 ? ['counts' => $style, 'answered' => $styleAnswered, 'total' => $styleTotal] : null,
        ];
    }
}
