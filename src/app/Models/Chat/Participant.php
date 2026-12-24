<?php

namespace App\Models\Chat;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.42 · Participante de una conversación (admin, miembro o solo lectura). left_at = ya no está. */
class Participant extends Model
{
    public const ROLES = ['admin' => 'Administra', 'member' => 'Participa', 'reader' => 'Solo lectura'];

    protected $table = 'chat_participants';

    protected $fillable = ['conversation_id', 'user_id', 'role', 'added_by', 'joined_at', 'left_at', 'removed_by', 'last_read_message_id', 'last_delivered_message_id', 'muted'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'left_at' => 'datetime', 'muted' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function canWrite(): bool
    {
        return $this->left_at === null && $this->role !== 'reader';
    }
}
