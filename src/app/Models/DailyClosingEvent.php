<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyClosingEvent extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = ['saved' => 'Borrador guardado', 'closed' => 'Turno cerrado', 'reopened' => 'Reabierto', 'sicf' => 'Recibido en el SICF', 'emailed' => 'Enviado por correo', 'whatsapp' => 'Enviado por WhatsApp', 'approved' => 'Aprobado', 'returned' => 'Devuelto para justificar', 'resent' => 'Reenviado con justificación'];

    protected $fillable = ['daily_closing_id', 'user_id', 'event', 'details'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->event] ?? $this->event;
    }
}
