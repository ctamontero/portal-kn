<?php

namespace App\Domain\Recruitment;

/**
 * 2.46 · Perfil de estilo de trabajo (modelo DISC: Dominante, Influyente, Estable, Concienzudo) de un candidato o empleado.
 * Se calcula con dos fuentes: la sección de estilo de la evaluación (lo que la persona dice de sí) y las conductas que marcó
 * el entrevistador (lo que se observó). No es un diagnóstico clínico ni decide una contratación: sirve para conocer, ubicar
 * y acompañar a la persona, y se verifica con el tiempo en su ficha.
 */
class Profile
{
    public const STYLES = ['D', 'I', 'S', 'C'];

    public const DEFAULT_LABELS = ['D' => 'Dominante · Resolutivo', 'I' => 'Influyente · Comunicador', 'S' => 'Estable · Servicial', 'C' => 'Concienzudo · Metódico'];

    /**
     * @param array|null $evaluationStyle ['counts' => [D => n…], 'answered' => n] (de Grader)
     * @param list<string> $observed letras de las conductas marcadas en la entrevista
     * @return array{scores: array<string, int>, primary: ?string, secondary: ?string, label: string, sources: array, model: string}
     */
    public static function compute(array $definition, ?array $evaluationStyle, array $observed): array
    {
        $weight = (float) ($definition['profile']['evaluation_weight'] ?? 0.5);
        $eval = self::shares($evaluationStyle['counts'] ?? [], (int) ($evaluationStyle['answered'] ?? 0));
        $obsCounts = array_fill_keys(self::STYLES, 0);
        foreach ($observed as $s) {
            if (isset($obsCounts[$s])) {
                $obsCounts[$s]++;
            }
        }
        $obs = self::shares($obsCounts, array_sum($obsCounts));
        if ($eval && $obs) {
            $mix = array_map(fn ($s) => $weight * $eval[$s] + (1 - $weight) * $obs[$s], array_combine(self::STYLES, self::STYLES));
        } else {
            $mix = $eval ?: $obs ?: array_fill_keys(self::STYLES, 0.0);
        }
        $scores = array_map(fn ($v) => (int) round($v), $mix);
        arsort($mix);
        $order = array_keys($mix);
        $primary = array_sum($scores) > 0 ? $order[0] : null;
        $secondary = $primary && $mix[$order[1]] >= 25 ? $order[1] : null;   // el segundo estilo cuenta si llega al 25 %

        return [
            'model' => 'DISC',
            'scores' => $scores,
            'primary' => $primary,
            'secondary' => $secondary,
            'label' => self::label($definition, $primary, $secondary),
            'sources' => ['evaluation' => $eval ? array_map(fn ($v) => (int) round($v), $eval) : null, 'interview' => $obs ? array_map(fn ($v) => (int) round($v), $obs) : null,
                'evaluation_weight' => $weight],
        ];
    }

    public static function label(array $definition, ?string $primary, ?string $secondary): string
    {
        if (! $primary) {
            return 'Sin datos suficientes';
        }
        $labels = ($definition['profile']['labels'] ?? []) + self::DEFAULT_LABELS;

        return $labels[$primary].($secondary ? ', con rasgos '.self::adjective($secondary) : '');
    }

    public static function adjective(string $s): string
    {
        return ['D' => 'resolutivos', 'I' => 'comunicativos', 'S' => 'serviciales', 'C' => 'metódicos'][$s] ?? '';
    }

    public static function description(array $definition, ?string $style): ?array
    {
        return $style ? ($definition['profile']['descriptions'][$style] ?? null) : null;
    }

    /** @return array<string, float>|null porcentajes (suman 100) */
    private static function shares(array $counts, int $total): ?array
    {
        if ($total <= 0) {
            return null;
        }
        $out = [];
        foreach (self::STYLES as $s) {
            $out[$s] = 100 * ((int) ($counts[$s] ?? 0)) / $total;
        }

        return $out;
    }
}
