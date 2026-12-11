<?php

namespace App\Domain\Orders;

use App\Domain\Identity\AccessControlException;
use App\Models\OrderSetting;
use App\Models\OrderSurvey;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use Illuminate\Support\Facades\DB;

/**
 * 2.34 · Encuesta de satisfacción al cerrar la orden (2.36: la orden la cierra después la oficina con «Cerrar orden»). La secretaría llama al cliente y anota las respuestas; con eso
 * se cierra el ticket en DomISP con el resultado en el comentario, y alimenta las métricas del técnico (y de su brigada).
 * Si el cliente no contesta (2 intentos) o no quiere, se cierra sin encuesta. Pasado el plazo, se cierra sola.
 */
class OrderSurveys
{
    public function __construct(private readonly WorkOrderService $orders)
    {
    }

    public function pending(WorkOrder $order): bool
    {
        return $order->status === 'completed' && $order->survey_status === 'pending';
    }

    /** @param array{on_time: bool, treatment: int, cleanliness: int, explained: bool, working: bool} $answers */
    public function save(User $actor, WorkOrder $order, array $answers, ?string $comment): OrderSurvey
    {
        $this->assert($actor, $order);
        foreach (OrderSurvey::QUESTIONS as $key => [$kind, $question]) {
            $v = $answers[$key] ?? null;
            $ok = $kind === 'yesno' ? is_bool($v) : (is_int($v) && $v >= 1 && $v <= 5);
            if (! $ok) {
                throw new AccessControlException('Falta la respuesta de: «'.$question.'»');
            }
        }
        $survey = DB::transaction(function () use ($actor, $order, $answers, $comment) {
            $survey = OrderSurvey::create(array_intersect_key($answers, OrderSurvey::QUESTIONS) + [
                'work_order_id' => $order->id, 'comment' => ($c = trim((string) $comment)) === '' ? null : mb_substr($c, 0, 1000),
                'score' => OrderSurvey::scoreOf($answers), 'surveyed_by' => $actor->id,
            ]);
            $order->forceFill(['survey_status' => 'done', 'survey_attempts' => $order->survey_attempts + 1])->save();
            $this->event($order, $actor, $survey->summary());

            return $survey;
        });

        return $survey;
    }

    /** El cliente no contestó: al segundo intento se cierra sin encuesta. */
    public function noAnswer(User $actor, WorkOrder $order): bool
    {
        $this->assert($actor, $order);
        $attempts = $order->survey_attempts + 1;
        $final = $attempts >= 2;
        $order->forceFill(['survey_attempts' => $attempts, 'survey_status' => $final ? 'no_answer' : 'pending'])->save();
        $this->event($order, $actor, $final ? 'Encuesta: el cliente no contestó (2 intentos). Se puede cerrar sin encuesta.' : 'Encuesta: el cliente no contestó (intento 1 de 2).');

        return $final;
    }

    public function refused(User $actor, WorkOrder $order): void
    {
        $this->assert($actor, $order);
        $order->forceFill(['survey_status' => 'refused', 'survey_attempts' => $order->survey_attempts + 1])->save();
        $this->event($order, $actor, 'Encuesta: el cliente no quiso responder.');
    }

    /** Órdenes por encuestar que pasaron el plazo: quedan sin encuesta (la oficina las cierra igual). */
    public function expire(): int
    {
        $hours = max(1, OrderSetting::current()->survey_close_hours);
        $n = 0;
        foreach (WorkOrder::where('status', 'completed')->where('survey_status', 'pending')->where('completed_at', '<', now()->subHours($hours))->get() as $order) {
            $order->forceFill(['survey_status' => 'skipped'])->save();
            $this->event($order, null, "Encuesta: no se hizo en {$hours} h. Se puede cerrar sin encuesta.");
            $n++;
        }

        return $n;
    }

    /**
     * 2.36 · Cierra la orden completada por el técnico: solo secretaría, encargado o superusuario (permiso orders.close)
     * y después de la encuesta (hecha, sin respuesta, rechazada o vencida). Aquí se cierra el ticket en DomISP.
     */
    public function close(User $actor, WorkOrder $order): void
    {
        if (! $actor->hasPermission('orders.close')) {
            throw new AccessControlException('Solo la secretaría, el encargado o un superusuario cierran las órdenes.');
        }
        if (! $order->awaitsClose()) {
            throw new AccessControlException($order->status === 'completed' ? 'La orden ya está cerrada.' : 'Solo se cierra una orden que el técnico ya completó.');
        }
        if ($order->survey_status === 'pending') {
            throw new AccessControlException('Primero haga la encuesta de satisfacción (o marque que el cliente no contestó o no quiso responder).');
        }
        $order->forceFill(['closed_at' => now(), 'closed_by' => $actor->id])->save();
        WorkOrderEvent::create(['work_order_id' => $order->id, 'user_id' => $actor->id, 'type' => 'closed', 'comment' => 'Orden cerrada por la oficina']);
        if ($order->remote_close_state === 'survey') {
            $order->forceFill(['remote_close_state' => 'pending'])->save();
            $this->orders->closeRemote($order->fresh(['technician', 'type']), $actor);
        }
    }

    private function assert(User $actor, WorkOrder $order): void
    {
        if (! $actor->hasPermission('orders.manage')) {
            throw new AccessControlException('Solo la oficina hace la encuesta de satisfacción.');
        }
        if (! $this->pending($order)) {
            throw new AccessControlException('Esta orden no tiene una encuesta pendiente.');
        }
    }

    private function event(WorkOrder $order, ?User $actor, string $text): void
    {
        WorkOrderEvent::create(['work_order_id' => $order->id, 'user_id' => $actor?->id, 'type' => 'survey', 'comment' => mb_substr($text, 0, 2000)]);
    }
}
