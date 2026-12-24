<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;

/** 2.42 · Período en que la oficina integró al técnico con el cliente (o al cliente con el técnico). Se usa en la fase de clientes. */
class Integration extends Model
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    public const KINDS = ['tech_sees_client' => 'Integrar técnico a la conversación con el cliente', 'client_sees_tech' => 'Integrar al cliente a la conversación con el técnico'];

    protected $table = 'chat_integrations';

    protected $fillable = ['conversation_id', 'kind', 'user_id', 'started_by', 'started_at', 'ended_by', 'ended_at'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
