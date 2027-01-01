<?php

namespace App\Models\Chat;

use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.42 · Una conversación de KN Chat. */
class Conversation extends Model
{
    public const TYPES = ['direct' => 'Directa', 'group' => 'Grupo', 'order' => 'Orden', 'client' => 'Cliente'];

    protected $table = 'chat_conversations';

    protected $fillable = ['type', 'title', 'direct_key', 'work_order_id', 'created_by', 'closed_at', 'closed_by', 'archived_at', 'last_message_id', 'last_message_at'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'archived_at' => 'datetime', 'last_message_at' => 'datetime'];
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class, 'conversation_id');
    }

    public function active(): HasMany
    {
        return $this->participants()->whereNull('left_at');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'conversation_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** 2.53 · En el historial (orden cerrada o cancelada): solo lectura. */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function participantFor(?User $user): ?Participant
    {
        if (! $user) {
            return null;
        }
        if ($this->relationLoaded('participants')) {
            return $this->participants->first(fn ($p) => $p->user_id === $user->id && $p->left_at === null);
        }

        return $this->active()->where('user_id', $user->id)->first();
    }

    /** Nombre que se muestra: en la directa, el nombre del otro. */
    public function displayName(?User $viewer = null): string
    {
        if ($this->type === 'direct') {
            // 2.55 · los superusuarios también están en las directas: el nombre sale de las dos personas de la conversación
            $pair = array_map('intval', explode('-', (string) $this->direct_key));
            $names = $this->participants->filter(fn ($p) => in_array($p->user_id, $pair, true))->mapWithKeys(fn ($p) => [$p->user_id => $p->user?->name]);
            if ($viewer && in_array($viewer->id, $pair, true)) {
                return $names->first(fn ($n, $id) => $id !== $viewer->id) ?? 'Conversación directa';
            }

            return $names->filter()->implode(' ↔ ') ?: 'Conversación directa';
        }
        if ($this->type === 'order') {
            $o = $this->workOrder;

            return $o ? trim($o->code.' · '.($o->client_name ?: $o->title)) : ($this->title ?: 'Orden');
        }

        return $this->title ?: 'Conversación';
    }

    public function icon(): string
    {
        return match ($this->type) { 'direct' => '👤', 'group' => '👥', 'order' => '🛠', 'client' => '📱', default => '💬' };
    }
}
