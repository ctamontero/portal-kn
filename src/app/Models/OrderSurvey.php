<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.34 · Encuesta de satisfacción del cliente al cerrar una orden. */
class OrderSurvey extends Model
{
    /** Preguntas cerradas: sí/no, o de 1 (pésimo) a 5 (excelente). Sí vale 5 y no vale 1 en la puntuación. */
    public const QUESTIONS = [
        'on_time' => ['yesno', '¿El técnico llegó en el tiempo acordado?', 'Llegó a tiempo'],
        'treatment' => ['scale', 'Describa el trato del técnico, siendo 1 pésimo y 5 excelente.', 'Trato'],
        'cleanliness' => ['scale', '¿Cómo quedaron la limpieza y el orden del trabajo? Siendo 1 pésimo y 5 excelente.', 'Limpieza y orden'],
        'explained' => ['yesno', '¿El técnico le explicó lo que hizo y cómo usar el servicio?', 'Le explicó'],
        'working' => ['yesno', '¿Su servicio quedó funcionando bien?', 'Servicio funcionando'],
    ];

    public const STATUSES = [
        'pending' => 'Por encuestar', 'done' => 'Encuestada', 'no_answer' => 'El cliente no contestó',
        'refused' => 'El cliente no quiso responder', 'skipped' => 'Sin encuesta (venció el plazo)',
    ];

    protected $fillable = ['work_order_id', 'on_time', 'treatment', 'cleanliness', 'explained', 'working', 'comment', 'score', 'surveyed_by'];

    protected function casts(): array
    {
        return ['on_time' => 'boolean', 'explained' => 'boolean', 'working' => 'boolean', 'treatment' => 'integer', 'cleanliness' => 'integer', 'score' => 'float'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function surveyor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'surveyed_by');
    }

    /** Puntuación 1–5: promedio de las respuestas (sí = 5, no = 1). */
    public static function scoreOf(array $a): float
    {
        $values = [];
        foreach (self::QUESTIONS as $key => [$kind]) {
            $values[] = $kind === 'yesno' ? ($a[$key] ? 5 : 1) : (int) $a[$key];
        }

        return round(array_sum($values) / count($values), 2);
    }

    public static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, ',', ''), '0'), ',');
    }

    /** Texto para el comentario del ticket y la historia de la orden. */
    public function summary(): string
    {
        $parts = [];
        foreach (self::QUESTIONS as $key => [$kind, , $short]) {
            $parts[] = $short.': '.($kind === 'yesno' ? ($this->{$key} ? 'Sí' : 'No') : $this->{$key}.'/5');
        }

        return 'Encuesta de satisfacción: '.self::fmt($this->score).'/5 · '.implode(' · ', $parts)
            .($this->comment ? ' · Comentario: '.$this->comment : '');
    }
}
