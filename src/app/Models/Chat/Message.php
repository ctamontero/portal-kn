<?php

namespace App\Models\Chat;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** 2.42 · Mensaje de KN Chat. Solo inserción: no se edita ni se borra (retirar = marcarlo). */
class Message extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'chat_messages';

    protected $fillable = ['conversation_id', 'user_id', 'sender_kind', 'sender_name', 'kind', 'body', 'reply_to_id', 'attachment_path', 'attachment_name',
        'attachment_mime', 'attachment_size', 'latitude', 'longitude', 'mentions', 'audience', 'channel', 'external_id', 'client_uuid', 'retracted_at', 'retracted_by'];

    protected function casts(): array
    {
        return ['mentions' => 'array', 'retracted_at' => 'datetime', 'created_at' => 'datetime', 'latitude' => 'float', 'longitude' => 'float'];
    }

    protected static function booted(): void
    {
        // Lo único que puede cambiar es la marca de «retirado»
        static::updating(function (Message $m) {
            if (array_diff(array_keys($m->getDirty()), ['retracted_at', 'retracted_by'])) {
                throw new LogicException('Los mensajes de KN Chat no se editan.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los mensajes de KN Chat no se borran.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function senderLabel(): string
    {
        return match ($this->sender_kind) {
            'system' => 'Sistema',
            'user' => $this->user?->name ?? 'Usuario',
            default => $this->sender_name ?: ucfirst($this->sender_kind),
        };
    }

    /** Texto corto para la lista de conversaciones y los avisos. */
    public function preview(): string
    {
        if ($this->retracted_at) {
            return 'Mensaje retirado';
        }

        return match ($this->kind) {
            'image' => '📷 Foto'.($this->body ? ': '.$this->body : ''),
            'audio' => '🎤 Nota de voz',
            'file' => '📎 '.($this->attachment_name ?: 'Archivo'),
            'location' => '📍 Ubicación',
            default => (string) $this->body,
        };
    }
}
