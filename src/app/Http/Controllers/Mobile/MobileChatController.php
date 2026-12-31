<?php

namespace App\Http\Controllers\Mobile;

use App\Domain\Chat\ChatService;
use App\Domain\Chat\OrderChat;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Chat\ChatController;
use App\Http\Controllers\Controller;
use App\Models\Chat\Conversation;
use App\Models\Chat\Message;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** 2.42 · KN Chat en la app Kamsys Agents: /portal/api/mobile/v1/chat/... (mismas reglas que la web). */
class MobileChatController extends Controller
{
    public function __construct(private readonly ChatService $chat)
    {
    }

    private function me(Request $request): User
    {
        $u = $request->user();
        abort_unless(ChatService::canUse($u), 403, 'Su usuario no tiene KN Chat.');

        return $u;
    }

    public function inbox(Request $request): JsonResponse
    {
        $u = $this->me($request);
        $items = $this->chat->inbox($u, trim((string) $request->query('q', '')), false, 200, $request->boolean('historial'));   // 2.53 · ?historial=1

        return response()->json(['data' => $items->map(fn ($i) => ChatController::summary($i, $u))->values(), 'unread' => $this->chat->unreadTotal($u)]);
    }

    public function users(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $list = User::with('roles:id,name')->where('is_active', true)->where('id', '!=', $me->id)->orderBy('name')->limit(300)->get()
            ->filter(fn (User $u) => ChatService::canUse($u))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->roles->pluck('name')->implode(', ')])->values();

        return response()->json(['data' => $list]);
    }

    public function direct(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        try {
            $c = $this->chat->direct($me, User::findOrFail($data['user_id']));
        } catch (AccessControlException $e) {
            abort(403, $e->getMessage());
        }

        return response()->json(['id' => $c->id]);
    }

    /** Conversación de una orden del técnico (o de cualquiera, para la oficina). */
    public function order(Request $request, WorkOrder $order, OrderChat $orders): JsonResponse
    {
        $u = $this->me($request);
        $office = $u->hasPermission('orders.view') || $u->hasPermission('orders.manage');
        abort_unless($office || $order->hasWorker($u->employee_id) || ChatService::seesAll($u), 404);
        $c = $orders->ensure($order);
        if (! $this->chat->canView($u, $c) && $office) {
            $this->chat->join($c, $u, 'member', $u);
        }
        abort_unless($this->chat->canView($u, $c), 404);

        return response()->json(['id' => $c->id]);
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        $u = $this->me($request);
        abort_unless($this->chat->canView($u, $conversation), 404);
        $list = $this->chat->messages($u, $conversation, $request->integer('after'), $request->integer('before') ?: null);
        if ($list->isNotEmpty() && $conversation->participantFor($u)) {
            $this->chat->markRead($u, $conversation, (int) $list->max('id'));
        }
        $conversation->load(['participants.user', 'workOrder']);

        return response()->json([
            'conversation' => ChatController::details($conversation, $u, $this->chat),
            'messages' => $list->map(fn (Message $m) => $this->chat->present($u, $m))->values(),
            'receipts' => $this->chat->receipts($u, $conversation),
        ]);
    }

    public function send(Request $request, Conversation $conversation): JsonResponse
    {
        $u = $this->me($request);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4000'],
            'reply_to' => ['nullable', 'integer'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'client_uuid' => ['nullable', 'string', 'max:40'],
            'voice' => ['nullable', 'boolean'],
            'file' => ['nullable', 'file', 'max:'.ChatService::MAX_FILE_KB],
        ]);
        try {
            $m = $this->chat->send($u, $conversation, $data, $request->file('file'), 'app');
        } catch (AccessControlException $e) {
            abort(403, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['message' => $this->chat->present($u, $m->fresh(['user', 'replyTo.user']))], 201);
    }

    public function read(Request $request, Conversation $conversation): JsonResponse
    {
        $this->chat->markRead($this->me($request), $conversation, $request->integer('up_to'));

        return response()->json(['ok' => true]);
    }

    public function delivered(Request $request): JsonResponse
    {
        $this->chat->markDelivered($this->me($request), $request->integer('up_to'));

        return response()->json(['ok' => true]);
    }

    public function retract(Request $request, Message $message): JsonResponse
    {
        try {
            $this->chat->retract($this->me($request), $message);
        } catch (AccessControlException $e) {
            abort(403, $e->getMessage());
        }

        return response()->json(['ok' => true]);
    }

    public function mute(Request $request, Conversation $conversation): JsonResponse
    {
        $p = $conversation->participantFor($this->me($request));
        abort_unless($p, 404);
        $p->update(['muted' => $request->boolean('muted')]);

        return response()->json(['muted' => $p->muted]);
    }

    public function file(Request $request, Message $message): Response
    {
        try {
            [$path, $name, $mime] = $this->chat->attachment($this->me($request), $message);
        } catch (AccessControlException $e) {
            abort(404);
        }

        return Storage::disk('local')->response($path, $name, ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=86400']);
    }
}
