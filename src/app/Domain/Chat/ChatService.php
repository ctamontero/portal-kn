<?php

namespace App\Domain\Chat;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Integration\Push\PushNotifier;
use App\Models\Chat\Conversation;
use App\Models\Chat\Message;
use App\Models\Chat\Participant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 2.42 · KN Chat: quién ve qué, envío de mensajes (texto, fotos, notas de voz, archivos, ubicación), participantes y avisos.
 *
 * Reglas:
 *  - Ve una conversación quien participa en ella; superusuario y gerente (chat.view_all) ven todas.
 *  - Crear grupos y agregar o sacar participantes: chat.manage (supervisor) y superusuario.
 *  - Los mensajes no se editan ni se borran; retirar uno lo marca, y quien ve todo o administra lo sigue viendo.
 */
class ChatService
{
    public const MAX_FILE_KB = 20480;

    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    public static function canUse(?User $u): bool
    {
        return (bool) $u?->hasPermission('chat.use');
    }

    public static function canManage(?User $u): bool
    {
        return (bool) $u?->hasPermission('chat.manage');
    }

    public static function seesAll(?User $u): bool
    {
        return (bool) $u?->hasPermission('chat.view_all');
    }

    public function canView(User $u, Conversation $c): bool
    {
        return self::canUse($u) && ($c->participantFor($u) !== null || self::seesAll($u));
    }

    public function canWrite(User $u, Conversation $c): bool
    {
        // 2.55 · el superusuario tiene acceso total: escribe en toda conversación, aun cerrada o en el historial
        if ($u->isSuperuser() && self::canUse($u)) {
            return true;
        }
        if (! self::canUse($u) || $c->isClosed() || $c->isArchived()) {
            return false;
        }
        $p = $c->participantFor($u);

        return $p ? $p->canWrite() : self::seesAll($u);   // quien ve todo entra a la conversación al escribir
    }

    public function assertView(User $u, Conversation $c): void
    {
        if (! $this->canView($u, $c)) {
            throw new AccessControlException('No participa en esta conversación.');
        }
    }

    // ---------------------------------------------------------------- bandeja

    /** Conversaciones del usuario con sus no leídos, la más reciente primero. $all = todas (solo quien ve todo). */
    public function inbox(User $u, string $q = '', bool $all = false, int $limit = 200, bool $archived = false): Collection
    {
        if ($u->isSuperuser()) {
            $this->joinAllAsSuperuser($u);   // 2.55 · entra a las conversaciones que se abrieron sin él
        }
        $all = $all && self::seesAll($u);
        $query = Conversation::query()->with(['participants.user', 'workOrder:id,code,client_name,title,status'])
            ->when($archived, fn ($w) => $w->whereNotNull('archived_at'), fn ($w) => $w->whereNull('archived_at'))   // 2.53 · activas o historial
            ->when(! $all, fn ($w) => $w->whereHas('participants', fn ($p) => $p->where('user_id', $u->id)->whereNull('left_at')))
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')->limit($limit);
        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
            $query->where(fn ($w) => $w->where('title', 'like', $like)
                ->orWhereHas('workOrder', fn ($o) => $o->where('code', 'like', $like)->orWhere('client_name', 'like', $like))
                ->orWhereHas('participants.user', fn ($p) => $p->where('name', 'like', $like)));
        }
        $list = $query->get();
        $unread = $this->unreadByConversation($u, $list->pluck('id')->all());
        $last = Message::with('user:id,name')->whereIn('id', $list->pluck('last_message_id')->filter()->all())->get()->keyBy('id');

        return $list->map(fn (Conversation $c) => (object) [
            'conversation' => $c,
            'name' => $c->displayName($u),
            'unread' => $unread[$c->id] ?? 0,
            'last' => $c->last_message_id ? $last->get($c->last_message_id) : null,
            'member' => $c->participantFor($u) !== null,
        ]);
    }

    /** @return array<int, int> conversación => no leídos */
    public function unreadByConversation(User $u, ?array $ids = null): array
    {
        return DB::table('chat_participants as p')
            ->join('chat_messages as m', fn ($j) => $j->on('m.conversation_id', '=', 'p.conversation_id')->on('m.id', '>', 'p.last_read_message_id'))
            ->join('chat_conversations as cv', 'cv.id', '=', 'p.conversation_id')->whereNull('cv.archived_at')   // 2.53 · el historial no cuenta
            ->where('p.user_id', $u->id)->whereNull('p.left_at')
            ->where(fn ($w) => $w->whereNull('m.user_id')->orWhere('m.user_id', '!=', $u->id))
            ->where('m.sender_kind', '!=', 'system')
            ->when($ids !== null, fn ($w) => $w->whereIn('p.conversation_id', $ids ?: [0]))
            ->groupBy('p.conversation_id')->selectRaw('p.conversation_id, COUNT(*) as n')->pluck('n', 'conversation_id')
            ->map(fn ($n) => (int) $n)->all();
    }

    public function unreadTotal(User $u): int
    {
        return array_sum($this->unreadByConversation($u));
    }

    /** Mensajes de una conversación (los más nuevos que $after, o la última página antes de $before). */
    public function messages(User $u, Conversation $c, int $after = 0, ?int $before = null, int $limit = 60): Collection
    {
        $this->assertView($u, $c);
        $q = $c->messages()->with(['user:id,name', 'replyTo.user:id,name']);
        if ($after > 0) {
            return $q->where('id', '>', $after)->orderBy('id')->limit(300)->get();
        }

        return $q->when($before, fn ($w) => $w->where('id', '<', $before))->orderByDesc('id')->limit($limit)->get()->reverse()->values();
    }

    /** Lo que ve cada uno de un mensaje (el retirado se oculta salvo a quien ve todo o administra). */
    public function present(User $viewer, Message $m, ?Conversation $c = null): array
    {
        $hide = $m->retracted_at && ! self::seesAll($viewer) && ! self::canManage($viewer);

        return [
            'id' => $m->id,
            'sender' => ['kind' => $m->sender_kind, 'user_id' => $m->user_id, 'name' => $m->senderLabel()],
            'mine' => $m->user_id === $viewer->id && $m->sender_kind === 'user',
            'kind' => $hide ? 'text' : $m->kind,
            'body' => $hide ? null : $m->body,
            'retracted' => (bool) $m->retracted_at,
            'reply_to' => $m->replyTo ? ['id' => $m->replyTo->id, 'name' => $m->replyTo->senderLabel(), 'text' => Str::limit($m->replyTo->retracted_at ? 'Mensaje retirado' : $m->replyTo->preview(), 90)] : null,
            'attachment' => ! $hide && $m->attachment_path ? ['name' => $m->attachment_name, 'mime' => $m->attachment_mime, 'size' => $m->attachment_size] : null,
            'location' => ! $hide && $m->latitude !== null ? ['lat' => $m->latitude, 'lng' => $m->longitude] : null,
            'channel' => $m->channel,
            'audience' => $m->audience,
            'at' => $m->created_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------- 2.55 · superusuarios en todas las conversaciones

    /** Agrega a todos los superusuarios activos a la conversación (en silencio, con rol «Administra»). */
    public function addSuperusers(Conversation $c): void
    {
        $supers = User::where('is_active', true)->whereHas('roles', fn ($r) => $r->where('slug', User::SUPERUSER_ROLE))->get();
        foreach ($supers as $su) {
            $p = $c->participantFor($su);
            if (! $p || $p->role !== 'admin') {
                $this->join($c, $su, 'admin', null, false);
            }
        }
    }

    /** Un superusuario entra a las conversaciones activas donde todavía no está. */
    public function joinAllAsSuperuser(User $su): void
    {
        Conversation::whereNull('archived_at')
            ->whereDoesntHave('participants', fn ($p) => $p->where('user_id', $su->id)->whereNull('left_at')->where('role', 'admin'))
            ->orderBy('id')->limit(500)->get()
            ->each(fn (Conversation $c) => $this->join($c, $su, 'admin', null, false));
    }

    // ---------------------------------------------------------------- crear conversaciones

    public function direct(User $me, User $other): Conversation
    {
        if (! self::canUse($me) || ! self::canUse($other) || $me->id === $other->id || ! $other->is_active) {
            throw new AccessControlException('No se puede abrir esa conversación.');
        }
        $key = min($me->id, $other->id).'-'.max($me->id, $other->id);

        return DB::transaction(function () use ($me, $other, $key) {
            $c = Conversation::where('direct_key', $key)->lockForUpdate()->first();
            if (! $c) {
                $c = Conversation::create(['type' => 'direct', 'direct_key' => $key, 'created_by' => $me->id]);
                foreach ([$me, $other] as $u) {
                    $this->join($c, $u, 'member', $me, false);
                }
                $this->addSuperusers($c);   // 2.55
            }

            return $c;
        });
    }

    /** @param list<int> $userIds */
    public function createGroup(User $by, string $title, array $userIds): Conversation
    {
        if (! self::canManage($by)) {
            throw new AccessControlException('Solo el supervisor o el superusuario crean grupos.');
        }
        $title = trim($title);
        if ($title === '') {
            throw new \InvalidArgumentException('Escriba el nombre del grupo.');
        }

        return DB::transaction(function () use ($by, $title, $userIds) {
            $c = Conversation::create(['type' => 'group', 'title' => mb_substr($title, 0, 150), 'created_by' => $by->id]);
            $this->join($c, $by, 'admin', $by, false);
            foreach (User::whereIn('id', $userIds)->where('is_active', true)->get() as $u) {
                if ($u->id !== $by->id && self::canUse($u)) {
                    $this->join($c, $u, 'member', $by, false);
                }
            }
            $this->addSuperusers($c);   // 2.55
            $this->system($c, $by->name.' creó el grupo «'.$c->title.'».');
            $this->audit->record('chat.group_created', $by, $c, null, ['title' => $c->title, 'members' => $c->active()->count()]);

            return $c;
        });
    }

    public function rename(User $by, Conversation $c, string $title): void
    {
        $this->assertManage($by, $c);
        $old = $c->title;
        $c->update(['title' => mb_substr(trim($title), 0, 150)]);
        $this->system($c, $by->name.' cambió el nombre a «'.$c->title.'».');
        $this->audit->record('chat.renamed', $by, $c, ['title' => $old], ['title' => $c->title]);
    }

    // ---------------------------------------------------------------- participantes

    public function addParticipant(User $by, Conversation $c, User $user, string $role = 'member'): void
    {
        $this->assertManage($by, $c);
        if (! self::canUse($user) || ! $user->is_active) {
            throw new AccessControlException('Ese usuario no usa KN Chat.');
        }
        $this->join($c, $user, in_array($role, ['admin', 'member', 'reader'], true) ? $role : 'member', $by);
        $this->audit->record('chat.participant_added', $by, $c, null, ['user' => $user->id, 'role' => $role]);
    }

    public function removeParticipant(User $by, Conversation $c, User $user): void
    {
        $this->assertManage($by, $c);
        $this->leave($c, $user, $by);
        $this->audit->record('chat.participant_removed', $by, $c, null, ['user' => $user->id]);
    }

    public function setRole(User $by, Conversation $c, User $user, string $role): void
    {
        $this->assertManage($by, $c);
        $p = $c->participantFor($user);
        if (! $p || ! in_array($role, ['admin', 'member', 'reader'], true) || $p->role === $role) {
            return;
        }
        $p->update(['role' => $role]);
        $this->system($c, $by->name.' cambió a '.$user->name.' a «'.Participant::ROLES[$role].'».');
        $this->audit->record('chat.participant_role', $by, $c, null, ['user' => $user->id, 'role' => $role]);
    }

    /** Agrega (o reactiva) a alguien. $announce = mensaje del sistema. */
    public function join(Conversation $c, User $user, string $role, ?User $by, bool $announce = true, ?string $note = null): Participant
    {
        $p = Participant::firstOrNew(['conversation_id' => $c->id, 'user_id' => $user->id]);
        $was = $p->exists && $p->left_at === null ? $p->role : null;
        if ($was === $role) {
            return $p;
        }
        $p->fill(['role' => $role, 'added_by' => $by?->id, 'left_at' => null, 'removed_by' => null,
            'joined_at' => $was ? $p->joined_at : now()]);
        if (! $p->exists) {
            // entra sin «no leídos» de lo anterior
            $p->last_read_message_id = $p->last_delivered_message_id = (int) $c->last_message_id;
        }
        $p->save();
        if ($announce) {
            $text = $note ?? ($was
                ? $user->name.' ahora está en «'.Participant::ROLES[$role].'».'
                : ($by && $by->id !== $user->id ? $by->name.' agregó a '.$user->name : $user->name.' entró a la conversación')
                    .($role === 'reader' ? ' (solo lectura).' : '.'));
            $this->system($c, $text);
        }

        return $p;
    }

    public function leave(Conversation $c, User $user, ?User $by): void
    {
        $p = $c->participantFor($user);
        if (! $p) {
            return;
        }
        $p->update(['left_at' => now(), 'removed_by' => $by?->id]);
        $this->system($c, $by && $by->id !== $user->id ? $by->name.' sacó a '.$user->name.' de la conversación.' : $user->name.' salió de la conversación.');
    }

    private function assertManage(User $by, Conversation $c): void
    {
        if (! self::canManage($by) || $c->type === 'direct') {
            throw new AccessControlException('Solo el supervisor o el superusuario administran los participantes.');
        }
    }

    // ---------------------------------------------------------------- mensajes

    /**
     * @param array{body?: ?string, reply_to?: ?int, latitude?: ?float, longitude?: ?float, client_uuid?: ?string, voice?: bool} $data
     */
    public function send(User $u, Conversation $c, array $data, ?UploadedFile $file = null, string $channel = 'portal'): Message
    {
        if (! $this->canWrite($u, $c)) {
            throw new AccessControlException($c->isArchived() ? 'La orden está cerrada o cancelada: su conversación está en el historial (solo lectura).'
                : ($c->isClosed() ? 'La conversación está cerrada.' : 'En esta conversación usted solo puede leer.'));
        }
        if (! empty($data['client_uuid'])) {
            $dup = $c->messages()->where('client_uuid', $data['client_uuid'])->first();
            if ($dup) {
                return $dup;   // la app reintentó un envío que ya llegó
            }
        }
        $body = trim((string) ($data['body'] ?? ''));
        $hasLocation = isset($data['latitude'], $data['longitude']);
        if ($body === '' && ! $file && ! $hasLocation) {
            throw new \InvalidArgumentException('El mensaje está vacío.');
        }
        $reply = ! empty($data['reply_to']) ? $c->messages()->whereKey((int) $data['reply_to'])->first() : null;

        $attrs = ['conversation_id' => $c->id, 'user_id' => $u->id, 'sender_kind' => 'user', 'body' => $body !== '' ? mb_substr($body, 0, 4000) : null,
            'reply_to_id' => $reply?->id, 'channel' => $channel, 'client_uuid' => $data['client_uuid'] ?? null, 'kind' => 'text'];
        if ($file) {
            $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
            $kind = str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'audio/') || ! empty($data['voice']) ? 'audio' : 'file');
            $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
            $path = $file->storeAs('chat/'.$c->id.'/'.now()->format('Y-m'), Str::uuid().'.'.preg_replace('/[^a-z0-9]/', '', $ext), 'local');
            $attrs += ['attachment_path' => $path, 'attachment_name' => mb_substr($file->getClientOriginalName() ?: 'archivo.'.$ext, 0, 200),
                'attachment_mime' => mb_substr($mime, 0, 100), 'attachment_size' => (int) $file->getSize()];
            $attrs['kind'] = $kind;
        } elseif ($hasLocation) {
            $attrs += ['latitude' => round((float) $data['latitude'], 7), 'longitude' => round((float) $data['longitude'], 7)];
            $attrs['kind'] = 'location';
        }
        $attrs['mentions'] = $this->mentions($c, $body) ?: null;

        $m = DB::transaction(function () use ($u, $c, $attrs) {
            if (! $c->participantFor($u)) {
                $this->join($c, $u, 'member', $u, true);   // quien ve todo entra al escribir
            }
            $m = Message::create($attrs + ['created_at' => now()]);
            $c->update(['last_message_id' => $m->id, 'last_message_at' => $m->created_at]);
            Participant::where('conversation_id', $c->id)->where('user_id', $u->id)->update(['last_read_message_id' => $m->id, 'last_delivered_message_id' => $m->id]);

            return $m;
        });
        $this->notify($c, $m, $u);

        return $m;
    }

    public function system(Conversation $c, string $text): Message
    {
        $m = Message::create(['conversation_id' => $c->id, 'sender_kind' => 'system', 'kind' => 'system', 'body' => mb_substr($text, 0, 2000),
            'channel' => 'system', 'created_at' => now()]);
        $c->forceFill(['last_message_id' => $m->id, 'last_message_at' => $m->created_at])->save();

        return $m;
    }

    public function retract(User $u, Message $m): void
    {
        $c = $m->conversation;
        $this->assertView($u, $c);
        $own = $m->user_id === $u->id && $m->sender_kind === 'user';
        if (! $own && ! $u->isSuperuser()) {
            throw new AccessControlException('Solo puede retirar sus propios mensajes.');
        }
        if ($m->retracted_at) {
            return;
        }
        $m->update(['retracted_at' => now(), 'retracted_by' => $u->id]);
        $this->audit->record('chat.message_retracted', $u, $c, null, ['message' => $m->id]);
    }

    public function markRead(User $u, Conversation $c, int $upTo): void
    {
        $upTo = min($upTo, (int) $c->last_message_id);
        Participant::where('conversation_id', $c->id)->where('user_id', $u->id)->whereNull('left_at')
            ->where('last_read_message_id', '<', $upTo)->update(['last_read_message_id' => $upTo, 'updated_at' => now()]);
        Participant::where('conversation_id', $c->id)->where('user_id', $u->id)->whereNull('left_at')
            ->where('last_delivered_message_id', '<', $upTo)->update(['last_delivered_message_id' => $upTo]);
    }

    /** La app avisa hasta qué mensaje (id global) ya recibió todo. */
    public function markDelivered(User $u, int $upTo): void
    {
        Participant::where('user_id', $u->id)->whereNull('left_at')->where('last_delivered_message_id', '<', $upTo)
            ->update(['last_delivered_message_id' => $upTo]);
    }

    /**
     * Estado de mis mensajes: «leído» si todos los demás participantes ya lo leyeron, «recibido» si les llegó a todos.
     *
     * @return array{read: int, delivered: int} id hasta el que está leído / recibido por todos
     */
    public function receipts(User $u, Conversation $c): array
    {
        $others = $c->active()->where('user_id', '!=', $u->id)->get(['last_read_message_id', 'last_delivered_message_id']);
        if ($others->isEmpty()) {
            return ['read' => 0, 'delivered' => 0];
        }

        return ['read' => (int) $others->min('last_read_message_id'), 'delivered' => (int) max($others->min('last_delivered_message_id'), $others->min('last_read_message_id'))];
    }

    /** @return list<int> usuarios mencionados con @Nombre o @usuario */
    private function mentions(Conversation $c, string $body): array
    {
        if (! str_contains($body, '@')) {
            return [];
        }
        $lower = mb_strtolower($body);
        $ids = [];
        foreach ($c->active()->with('user:id,name,username')->get() as $p) {
            $u = $p->user;
            if (! $u) {
                continue;
            }
            $first = mb_strtolower(Str::before((string) $u->name, ' '));
            foreach (array_filter([mb_strtolower((string) $u->name), mb_strtolower((string) $u->username), $first]) as $handle) {
                if (str_contains($lower, '@'.$handle)) {
                    $ids[] = $u->id;
                    break;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function notify(Conversation $c, Message $m, User $from): void
    {
        if (! $this->push->enabled()) {
            return;
        }
        $mentions = $m->mentions ?? [];
        $title = $c->type === 'direct' ? $from->name : $c->displayName($from).' · '.$from->name;
        foreach ($c->active()->where('user_id', '!=', $from->id)->get() as $p) {
            if ($p->muted && ! in_array($p->user_id, $mentions, true)) {
                continue;
            }
            try {
                $this->push->toUser($p->user_id, (in_array($p->user_id, $mentions, true) ? '@ ' : '').$title, Str::limit($m->preview(), 140),
                    ['type' => 'chat', 'conversation_id' => (string) $c->id, 'message_id' => (string) $m->id], 'chat', 'chat-'.$c->id);
            } catch (\Throwable $e) {
                Log::warning('KN Chat aviso: '.$e->getMessage());
            }
        }
    }

    /** Archivo adjunto (para descargarlo). */
    public function attachment(User $u, Message $m): array
    {
        $this->assertView($u, $m->conversation);
        $hidden = $m->retracted_at && ! self::seesAll($u) && ! self::canManage($u);
        abort_if($hidden || ! $m->attachment_path || ! Storage::disk('local')->exists($m->attachment_path), 404);

        return [$m->attachment_path, $m->attachment_name, $m->attachment_mime];
    }
}
