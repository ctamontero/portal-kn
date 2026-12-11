<?php

namespace App\Domain\Orders;

use App\Integration\Domisp\DomispClient;
use App\Integration\Domisp\DomispException;
use App\Models\DomispSyncRun;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Trae los tickets de DomISP (cada 5 minutos o a mano) y reintenta los cierres pendientes.
 *  - Ticket nuevo y abierto → orden «Pendiente» (o «Asignada» si el técnico de DomISP está enlazado).
 *  - Ticket ya importado → se actualizan los datos del cliente y el estado remoto.
 *  - Ticket cerrado directamente en DomISP → la orden abierta se completa con esa nota.
 */
class DomispSync
{
    public const CLOSED_STATUSES = ['closed', 'cerrada', 'cerrado', 'completed', 'completada', 'completado', 'resuelta', 'resuelto', 'resolved', 'solved',
        'finalizada', 'finalizado', 'finished', 'done', 'terminada', 'terminado', 'ejecutada', 'ejecutado',
        // 2.23 · estados con que DomISP puede dar por terminada una instalación
        'installed', 'instalada', 'instalado', 'activated', 'activada', 'activado', 'conectada', 'conectado'];

    /** 2.23 · Anuladas en DomISP: se cancelan en el portal. */
    public const CANCELLED_STATUSES = ['cancelled', 'canceled', 'cancelada', 'cancelado', 'anulada', 'anulado', 'rechazada', 'rechazado', 'deleted', 'eliminada'];

    /** 2.23 · Sincronizaciones seguidas sin aparecer en la lista de DomISP para darla por cerrada allá. */
    public const MISSING_RUNS_TO_CLOSE = 2;

    public function __construct(private readonly DomispClient $client, private readonly WorkOrderService $orders)
    {
    }

    public function run(string $trigger = 'schedule', ?User $user = null): DomispSyncRun
    {
        $run = DomispSyncRun::create(['trigger' => $trigger, 'user_id' => $user?->id, 'started_at' => now(),
            'received' => 0, 'imported' => 0, 'updated' => 0, 'closed_remotely' => 0, 'errors' => 0]);
        $lock = Cache::lock('domisp-sync', 240);
        if (! $lock->get()) {
            return $this->finish($run, 'Ya hay una sincronización en curso.');
        }
        try {
            if (! $this->client->isReady()) {
                return $this->finish($run, 'DomISP no está configurado o está desactivado.');
            }
            $limit = max(1, min(500, (int) $this->client->settings()->option('import_limit', 100)));
            $staffMap = Employee::whereNotNull('domisp_staff_id')->get()->keyBy('domisp_staff_id');
            $messages = [];

            foreach (WorkOrderType::where('is_active', true)->whereNotNull('domisp_type')->get() as $type) {
                try {
                    $remote = $this->client->orders($type->domisp_type, $limit);
                } catch (DomispException $e) {
                    $run->errors++;
                    $messages[] = "{$type->name}: {$e->getMessage()}";
                    continue;
                }
                $run->received += count($remote);
                $seen = [];
                $failed = false;
                foreach ($remote as $item) {
                    $seen[] = (int) DomispClient::pick($item, ['id', 'order_id', 'trouble_order_id']);
                    try {
                        $this->apply($run, $type, $item, $staffMap);
                    } catch (\Throwable $e) {
                        $failed = true;
                        $run->errors++;
                        $messages[] = mb_substr($e->getMessage(), 0, 200);
                    }
                }
                // 2.23 · Si la lista llegó completa (menos que el límite) y sin errores, las órdenes abiertas de este tipo
                // que ya no aparecen se cerraron en DomISP: a la segunda sincronización seguida se cierran aquí también.
                if (! $failed && count($remote) < $limit) {
                    $this->missing($run, $type, $seen);
                }
            }

            foreach (WorkOrder::whereIn('remote_close_state', ['pending', 'failed', 'mapping_required'])->limit(50)->get() as $pending) {
                $this->orders->closeRemote($pending);
            }

            return $this->finish($run, $messages ? implode(' · ', array_slice($messages, 0, 5)) : 'OK');
        } finally {
            $lock->release();
        }
    }

    private function apply(DomispSyncRun $run, WorkOrderType $type, array $item, $staffMap): void
    {
        $remoteId = (int) DomispClient::pick($item, ['id', 'order_id', 'trouble_order_id']);
        if ($remoteId < 1) {
            return;
        }
        $status = mb_substr((string) DomispClient::pick($item, ['status', 'state'], 'pending'), 0, 60);
        $closed = in_array(mb_strtolower(trim($status)), self::CLOSED_STATUSES, true);
        $cancelled = in_array(mb_strtolower(trim($status)), self::CANCELLED_STATUSES, true);
        $data = $this->normalize($item);
        $order = WorkOrder::where('domisp_order_id', $remoteId)->first();

        if (! $order) {
            if ($closed || $cancelled) {
                return; // no se importan tickets que ya llegan cerrados
            }
            $staffId = (int) DomispClient::pick($item, ['assigned_staff_id', 'staff_id', 'assigned_to'], 0);
            $this->orders->createFromRemote($type, $data + [
                'domisp_order_id' => $remoteId, 'domisp_status' => $status, 'remote_synced_at' => now(),
            ], $staffId ? $staffMap->get($staffId) : null);
            $run->imported++;

            return;
        }

        unset($data['opened_at']); // la fecha de apertura y el tiempo límite no cambian después de importar
        $order->fill(array_filter($data, fn ($v) => $v !== null && $v !== ''));
        $order->forceFill(['domisp_status' => $status, 'remote_synced_at' => now(), 'remote_missing_runs' => 0]);
        $statusChanged = $order->isDirty('domisp_status');
        $order->save();
        if ($statusChanged) {
            $run->updated++;
            $this->orders->recordRemoteEvent($order, 'remote_updated', null, null, "Estado en DomISP: {$status}");
        }
        if ($closed && $order->isOpen()) {
            $from = $order->status;
            $order->forceFill([
                'status' => 'completed', 'completed_at' => now(), 'closed_at' => now(), 'remote_close_state' => 'closed',
                'resolution' => $order->resolution ?: 'Cerrada directamente en DomISP.',
            ])->save();
            $this->orders->recordRemoteEvent($order, 'remote_closed', $from, 'completed', 'El ticket se cerró directamente en DomISP.');
            $run->closed_remotely++;
        } elseif ($cancelled && $order->isOpen()) {
            $from = $order->status;
            $order->forceFill(['status' => 'cancelled', 'remote_close_state' => 'closed',
                'resolution' => $order->resolution ?: 'Anulada en DomISP ('.$status.').'])->save();
            $this->orders->recordRemoteEvent($order, 'remote_closed', $from, 'cancelled', "El ticket se anuló en DomISP ({$status}).");
            $run->closed_remotely++;
        }
    }

    /** @param  list<int>  $seen */
    private function missing(DomispSyncRun $run, WorkOrderType $type, array $seen): void
    {
        $open = WorkOrder::where('work_order_type_id', $type->id)->whereNotNull('domisp_order_id')
            ->whereIn('status', WorkOrder::OPEN)->whereNotIn('domisp_order_id', $seen ?: [0])->get();
        foreach ($open as $order) {
            $runs = min(255, (int) $order->remote_missing_runs + 1);
            if ($runs < self::MISSING_RUNS_TO_CLOSE) {
                $order->forceFill(['remote_missing_runs' => $runs])->save();

                continue;
            }
            $from = $order->status;
            $order->forceFill([
                'status' => 'completed', 'completed_at' => now(), 'closed_at' => now(), 'remote_close_state' => 'closed', 'remote_missing_runs' => $runs,
                'resolution' => $order->resolution ?: 'Cerrada en DomISP (ya no aparece como pendiente).',
            ])->save();
            $this->orders->recordRemoteEvent($order, 'remote_closed', $from, 'completed', 'El ticket ya no aparece como pendiente en DomISP: se cerró allá.');
            $run->closed_remotely++;
        }
    }

    /** Datos del ticket con los nombres que usa el portal. */
    private function normalize(array $item): array
    {
        $text = fn (array $keys, int $max) => ($v = trim((string) DomispClient::pick($item, $keys, ''))) === '' ? null : mb_substr($v, 0, $max);
        [$lat, $lng, $reference] = self::coordinates((string) DomispClient::pick($item, ['coordenadas', 'coordinates', 'gps', 'location'], ''));
        $created = DomispClient::pick($item, ['created_at', 'created_on', 'date_created', 'created', 'date']);
        try {
            $opened = $created ? Carbon::parse((string) $created) : null;
        } catch (\Throwable) {
            $opened = null;
        }
        $nic = $text(['nic', 'service_nic', 'account'], 60);
        $client = $text(['client_name', 'customer_name', 'subscriber_name', 'name'], 190);

        return [
            'nic' => $nic ? mb_strtoupper($nic) : null,
            'client_name' => $client,
            'client_phone' => $text(['phone', 'client_phone', 'customer_phone', 'telefono'], 60),
            'address' => $text(['address', 'client_address', 'customer_address', 'direccion'], 500),
            'zone' => $text(['zone_name', 'zone'], 120),
            'plan_name' => $text(['plan_name', 'plan'], 120),
            'latitude' => $lat,
            'longitude' => $lng,
            'location_reference' => $reference,
            'title' => $text(['title', 'subject'], 255) ?? trim('Ticket '.($client ?? $nic ?? '')),
            'description' => $text(['details', 'description', 'observations', 'observaciones'], 5000),
            'opened_at' => $opened && $opened->isPast() ? $opened : now(),
        ];
    }

    /** «18.4521,-69.6312» → [lat, lng, null]; otro texto → [null, null, texto]. */
    public static function coordinates(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [null, null, null];
        }
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $raw, $m)) {
            $lat = (float) $m[1];
            $lng = (float) $m[2];
            if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
                return [$lat, $lng, null];
            }
        }

        return [null, null, mb_substr($raw, 0, 255)];
    }

    private function finish(DomispSyncRun $run, string $message): DomispSyncRun
    {
        $run->forceFill(['message' => mb_substr($message, 0, 1000), 'finished_at' => now()])->save();

        return $run;
    }
}
