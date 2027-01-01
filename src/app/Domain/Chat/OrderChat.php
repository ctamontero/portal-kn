<?php

namespace App\Domain\Chat;

use App\Models\Chat\Conversation;
use App\Models\Chat\Participant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 2.42 · La conversación de cada orden: se abre sola con la orden, entran el técnico (o la brigada), la secretaria y el supervisor;
 * si se reasigna, entra el nuevo técnico y el anterior queda como lector. Los cambios de la orden aparecen como mensajes del sistema.
 */
class OrderChat
{
    /** Roles de oficina que entran a todas las conversaciones de orden. */
    public const OFFICE_ROLES = ['secretaria', 'encargado'];

    public function __construct(private readonly ChatService $chat)
    {
    }

    public static function conversationFor(WorkOrder $order): ?Conversation
    {
        return Conversation::where('work_order_id', $order->id)->first();
    }

    public function ensure(WorkOrder $order): Conversation
    {
        $c = Conversation::firstOrCreate(['work_order_id' => $order->id], ['type' => 'order', 'title' => $order->code, 'created_by' => $order->created_by]);
        if ($c->wasRecentlyCreated) {
            $office = User::where('is_active', true)->whereHas('roles', fn ($r) => $r->whereIn('slug', self::OFFICE_ROLES))->get();
            if ($order->created_by && ($creator = User::find($order->created_by)) && $creator->is_active) {
                $office->push($creator);
            }
            foreach ($office->unique('id') as $u) {
                if (ChatService::canUse($u)) {
                    $this->chat->join($c, $u, 'member', null, false);
                }
            }
            $this->chat->system($c, 'Conversación de la orden '.$order->code.' · '.trim(($order->client_name ?: $order->title).($order->type ? ' · '.$order->type->name : '')));
            $this->syncCrew($order, $c, false);
            $this->chat->addSuperusers($c);   // 2.55 · los superusuarios entran a toda conversación que se abre
        }

        return $c;
    }

    /** Técnico principal y compañeros como participantes; los técnicos que ya no están en la orden quedan como lectores. */
    public function syncCrew(WorkOrder $order, ?Conversation $c = null, bool $announce = true): void
    {
        $c ??= $this->ensure($order);
        $order->loadMissing(['technician.user', 'members.user']);
        $crew = collect([$order->technician?->user])->concat($order->members->map(fn ($e) => $e->user))->filter(fn ($u) => $u && $u->is_active)->unique('id');
        foreach ($crew as $u) {
            if (ChatService::canUse($u)) {
                $this->chat->join($c, $u, 'member', null, $announce);
            }
        }
        // Técnicos de campo que estaban y ya no son de la orden: pasan a solo lectura
        $crewIds = $crew->pluck('id')->all();
        $c->active()->with('user')->whereNotIn('user_id', $crewIds ?: [0])->where('role', 'member')->get()
            ->filter(fn (Participant $p) => $p->user && $p->user->hasPermission('orders.own') && ! $p->user->hasPermission('orders.manage'))
            ->each(fn (Participant $p) => $this->chat->join($c, $p->user, 'reader', null, $announce, $p->user->name.' ya no está asignado: queda como lector.'));
    }

    /** Un evento de la historia de la orden → mensaje del sistema en su conversación. */
    public function onEvent(WorkOrderEvent $e): void
    {
        $text = $this->describe($e);
        if ($text === null) {
            return;
        }
        try {
            $order = WorkOrder::find($e->work_order_id);
            if (! $order) {
                return;
            }
            $c = $this->ensure($order);
            if ($e->type === 'assigned' || ($e->type === 'note' && str_starts_with((string) $e->comment, 'Brigada'))) {
                $this->syncCrew($order->fresh(), $c);
            }
            $who = $e->user_id ? User::find($e->user_id)?->name : null;
            $this->chat->system($c, $text.($who && ! in_array($e->type, ['assigned'], true) ? ' · '.$who : ''));
            $this->archiveIfDone($order->fresh(), $c, $e);
        } catch (\Throwable $ex) {
            Log::warning('KN Chat (orden '.$e->work_order_id.'): '.$ex->getMessage());   // el chat nunca frena la orden
        }
    }

    /**
     * 2.53 · Orden cerrada por la oficina o cancelada → su conversación pasa al historial (solo lectura, sin no leídos).
     * Si la orden se reabre o se reactiva, vuelve a las activas.
     */
    public function archiveIfDone(WorkOrder $order, Conversation $c, ?WorkOrderEvent $e = null): void
    {
        $done = $order->status === 'cancelled' || $order->closed_at !== null;
        if ($done && ! $c->isArchived()) {
            $this->chat->system($c, '🗄 Conversación archivada: la orden está '.($order->status === 'cancelled' ? 'cancelada' : 'cerrada').'. Queda en el historial.');
            $c->forceFill(['archived_at' => now()])->save();
        } elseif (! $done && $c->isArchived() && in_array($order->status, WorkOrder::OPEN, true)) {
            $c->forceFill(['archived_at' => null])->save();
            $this->chat->system($c, '♻ La orden se reactivó: la conversación vuelve a las activas.');
        }
    }

    private function describe(WorkOrderEvent $e): ?string
    {
        $c = trim((string) $e->comment);

        return match ($e->type) {
            'imported' => '📥 Orden importada de DomISP'.($c ? ' ('.$c.')' : '').'.',
            'created' => '🆕 Orden creada.',
            'assigned' => '👷 Asignada'.($c ? ': '.$c : '.'),
            'note' => str_starts_with($c, 'Brigada') || str_starts_with($c, 'Sin compañeros') ? '👥 '.$c : '📝 Nota: '.$c,
            'status_changed' => $e->from_status === 'postponed' && $e->to_status !== 'postponed' && ! in_array($e->to_status, ['completed', 'cancelled'], true) ? '▶ Reanudada.' : match ($e->to_status) {
                'en_route' => '🚗 En camino.',
                'in_progress' => '🔧 En trabajo.',
                'postponed' => '⏸ Pospuesta'.(($e->details['until'] ?? null) ? ' hasta '.Carbon::parse($e->details['until'])->format('d/m/Y h:i A') : '').($c ? ': '.$c : '.'),
                'completed' => '✅ Completada'.($c ? ': '.$c : '.'),
                'cancelled' => '✖ Cancelada'.($c ? ': '.$c : '.'),
                'assigned' => '👷 Asignada.',
                default => '↪ Estado: '.(WorkOrder::STATUSES[$e->to_status] ?? $e->to_status).'.',
            },
            'signed' => '✍ '.$c.'.',
            'client_absent' => '🚪 '.$c.'.',
            'no_signature_approved' => '✔ Aprobada sin firma del cliente.',
            'survey' => '⭐ Encuesta de satisfacción registrada.',
            'nap_checked' => '📦 Caja NAP actualizada.',
            'ftth_connected' => '🔌 '.($c ?: 'Conectado a la NAP').'.',
            'closed' => '🔒 Cerrada por la oficina.',
            default => null,   // pasos, evidencias y sincronización con DomISP no van al chat
        };
    }
}
