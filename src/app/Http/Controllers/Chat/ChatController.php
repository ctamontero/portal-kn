<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Chat\ChatService;
use App\Domain\Chat\OrderChat;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\Chat\Conversation;
use App\Models\Chat\Message;
use App\Models\Chat\Participant;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** 2.42 · KN Chat en el portal web: la página y su API (la página consulta cada pocos segundos). */
class ChatController extends Controller
{
    public function __construct(private readonly ChatService $chat)
    {
    }

    public function index(Request $request): View
    {
        $u = $request->user();
        $open = $request->integer('c') ?: null;
        if ($open) {
            $c = Conversation::find($open);
            abort_unless($c && $this->chat->canView($u, $c), 404);
        }

        return view('chat.index', ['open' => $open, 'canManage' => ChatService::canManage($u), 'seesAll' => ChatService::seesAll($u)]);
    }

    /** Conversación de una orden (se crea si todavía no existe). */
    public function order(Request $request, WorkOrder $order, OrderChat $orders): RedirectResponse
    {
        $u = $request->user();
        $office = $u->hasPermission('orders.view') || $u->hasPermission('orders.manage');
        abort_unless($office || $order->hasWorker($u->employee_id) || ChatService::seesAll($u), 404);
        $c = $orders->ensure($order);
        if (! $this->chat->canView($u, $c) && $office && ChatService::canUse($u)) {
            $this->chat->join($c, $u, 'member', $u);   // la oficina entra a la conversación de cualquier orden que ve
        }
        abort_unless($this->chat->canView($u, $c), 404);

        return redirect()->route('chat.index', ['c' => $c->id]);
    }

    public function inbox(Request $request): JsonResponse
    {
        $u = $request->user();
        $items = $this->chat->inbox($u, trim((string) $request->query('q', '')), $request->boolean('all'), 200, $request->boolean('historial'));

        return response()->json([
            'data' => $items->map(fn ($i) => self::summary($i, $u))->values(),
            'unread' => $this->chat->unreadTotal($u),
        ]);
    }

    public function unread(Request $request): JsonResponse
    {
        return response()->json(['unread' => $this->chat->unreadTotal($request->user())]);
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        $u = $request->user();
        $this->guard(fn () => $this->chat->assertView($u, $conversation));
        $after = $request->integer('after');
        $list = $this->chat->messages($u, $conversation, $after, $request->integer('before') ?: null);
        if ($list->isNotEmpty() && $conversation->participantFor($u)) {
            $this->chat->markRead($u, $conversation, (int) $list->max('id'));
        }
        $conversation->load(['participants.user', 'workOrder']);

        return response()->json([
            'conversation' => self::details($conversation, $u, $this->chat),
            'messages' => $list->map(fn (Message $m) => $this->chat->present($u, $m))->values(),
            'receipts' => $this->chat->receipts($u, $conversation),
        ]);
    }

    public function send(Request $request, Conversation $conversation): JsonResponse
    {
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4000'],
            'reply_to' => ['nullable', 'integer'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'client_uuid' => ['nullable', 'string', 'max:40'],
            'voice' => ['nullable', 'boolean'],
            'file' => ['nullable', 'file', 'max:'.ChatService::MAX_FILE_KB],
        ]);
        $u = $request->user();
        $m = $this->guard(fn () => $this->chat->send($u, $conversation, $data, $request->file('file'), $request->attributes->get('kn_channel', 'portal')));

        return response()->json(['message' => $this->chat->present($u, $m->fresh(['user', 'replyTo.user']))], 201);
    }

    public function read(Request $request, Conversation $conversation): JsonResponse
    {
        $this->chat->markRead($request->user(), $conversation, $request->integer('up_to'));

        return response()->json(['ok' => true]);
    }

    public function retract(Request $request, Message $message): JsonResponse
    {
        $this->guard(fn () => $this->chat->retract($request->user(), $message));

        return response()->json(['ok' => true]);
    }

    public function file(Request $request, Message $message): Response
    {
        [$path, $name, $mime] = $this->guard(fn () => $this->chat->attachment($request->user(), $message));
        $inline = str_starts_with((string) $mime, 'image/') || str_starts_with((string) $mime, 'audio/') || $mime === 'application/pdf';

        return Storage::disk('local')->response($path, $name, ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=86400'], $inline ? 'inline' : 'attachment');
    }

    /** Personas con quien se puede conversar. */
    public function users(Request $request): JsonResponse
    {
        $me = $request->user();
        $q = trim((string) $request->query('q', ''));
        $list = User::with('roles:id,name,slug')->where('is_active', true)->where('id', '!=', $me->id)
            ->when($q !== '', fn ($w) => $w->where('name', 'like', '%'.$q.'%'))->orderBy('name')->limit(300)->get()
            ->filter(fn (User $u) => ChatService::canUse($u))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->roles->pluck('name')->implode(', ')])->values();

        return response()->json(['data' => $list]);
    }

    public function direct(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $c = $this->guard(fn () => $this->chat->direct($request->user(), User::findOrFail($data['user_id'])));

        return response()->json(['id' => $c->id]);
    }

    public function group(Request $request): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:150'], 'users' => ['array'], 'users.*' => ['integer']]);
        $c = $this->guard(fn () => $this->chat->createGroup($request->user(), $data['title'], $data['users'] ?? []));

        return response()->json(['id' => $c->id]);
    }

    public function addParticipant(Request $request, Conversation $conversation): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'role' => ['nullable', 'in:admin,member,reader']]);
        $this->guard(fn () => $this->chat->addParticipant($request->user(), $conversation, User::findOrFail($data['user_id']), $data['role'] ?? 'member'));

        return response()->json(['ok' => true]);
    }

    public function removeParticipant(Request $request, Conversation $conversation, User $user): JsonResponse
    {
        $this->guard(fn () => $this->chat->removeParticipant($request->user(), $conversation, $user));

        return response()->json(['ok' => true]);
    }

    public function role(Request $request, Conversation $conversation, User $user): JsonResponse
    {
        $data = $request->validate(['role' => ['required', 'in:admin,member,reader']]);
        $this->guard(fn () => $this->chat->setRole($request->user(), $conversation, $user, $data['role']));

        return response()->json(['ok' => true]);
    }

    public function rename(Request $request, Conversation $conversation): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:150']]);
        abort_if($conversation->type !== 'group', 422);
        $this->guard(fn () => $this->chat->rename($request->user(), $conversation, $data['title']));

        return response()->json(['ok' => true]);
    }

    public function mute(Request $request, Conversation $conversation): JsonResponse
    {
        $p = $conversation->participantFor($request->user());
        abort_unless($p, 404);
        $p->update(['muted' => $request->boolean('muted')]);

        return response()->json(['muted' => $p->muted]);
    }

    public function leave(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless($conversation->type === 'group', 422, 'Solo se puede salir de los grupos.');
        $this->chat->leave($conversation, $request->user(), $request->user());

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ formato JSON (también lo usa la app)

    public static function summary(object $i, User $viewer): array
    {
        $c = $i->conversation;

        return [
            'id' => $c->id, 'type' => $c->type, 'icon' => $c->icon(), 'name' => $i->name, 'unread' => $i->unread, 'member' => $i->member,
            'closed' => $c->isClosed(), 'archived' => $c->isArchived(),
            'order' => $c->workOrder ? ['id' => $c->workOrder->id, 'code' => $c->workOrder->code, 'status' => $c->workOrder->statusLabel()] : null,
            'last' => $i->last ? ['text' => \Illuminate\Support\Str::limit($i->last->preview(), 80), 'who' => $i->last->sender_kind === 'system' ? null : ($i->last->user_id === $viewer->id ? 'Usted' : $i->last->senderLabel()),
                'at' => $i->last->created_at?->toIso8601String()] : null,
            'at' => ($c->last_message_at ?? $c->created_at)?->toIso8601String(),
        ];
    }

    public static function details(Conversation $c, User $viewer, ChatService $chat): array
    {
        $me = $c->participantFor($viewer);

        return [
            'id' => $c->id, 'type' => $c->type, 'name' => $c->displayName($viewer), 'icon' => $c->icon(), 'title' => $c->title,
            'order' => $c->workOrder ? ['id' => $c->workOrder->id, 'code' => $c->workOrder->code, 'status' => $c->workOrder->statusLabel(),
                'url' => route('orders.show', $c->workOrder)] : null,
            'can_write' => $chat->canWrite($viewer, $c), 'can_manage' => ChatService::canManage($viewer) && $c->type !== 'direct',
            'archived' => $c->isArchived(),   // 2.53
            'member' => (bool) $me, 'muted' => (bool) $me?->muted, 'role' => $me?->role,
            'participants' => $c->participants->whereNull('left_at')->sortBy(fn ($p) => $p->user?->name)->map(fn (Participant $p) => [
                'user_id' => $p->user_id, 'name' => $p->user?->name, 'role' => $p->role, 'role_label' => Participant::ROLES[$p->role] ?? $p->role,
            ])->values(),
        ];
    }

    /** Convierte las reglas de acceso en 403 y los datos inválidos en 422. */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (AccessControlException $e) {
            abort(403, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }
}
