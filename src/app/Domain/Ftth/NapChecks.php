<?php

namespace App\Domain\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Domain\Orders\WorkOrderService;
use App\Models\FtthElement;
use App\Models\FtthNapCheck;
use App\Models\FtthPort;
use App\Models\FtthSetting;
use App\Models\OrderSetting;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use Illuminate\Support\Facades\DB;

/**
 * 2.35 · Actualizar la caja NAP al cerrar la orden. El técnico marca cada puerto como libre, ocupado o dañado.
 *  - Ocupado o dañado y libre en el portal: se registra solo («ocupado sin registrar» / «puerto dañado»).
 *  - Libre y en el portal con una de esas marcas: se libera solo.
 *  - Libre (o dañado) y en el portal con un cliente: queda como diferencia para que la oficina la revise (nunca se suelta solo).
 */
class NapChecks
{
    public function __construct(private readonly FtthService $ftth, private readonly AuditLogger $audit)
    {
    }

    public function mode(): string
    {
        return OrderSetting::current()->nap_check_mode ?: 'optional';
    }

    public static function canCheck(User $user, WorkOrder $order): bool
    {
        if ($user->hasPermission('ftth.manage') && $order->status !== 'cancelled') {
            return true;
        }

        return $order->status === 'in_progress' && WorkOrderService::canWork($user, $order);
    }

    /** NAP a revisar: la del cliente, o la más cercana con coordenadas. */
    public function target(WorkOrder $order, ?int $napId = null): ?FtthElement
    {
        if ($napId) {
            return FtthElement::where('type', 'nap')->find($napId);
        }
        $port = $order->ftthPort()->with('element')->first()
            ?? ($order->nic ? FtthPort::active()->with('element')->where('nic', $order->nic)->latest('id')->first() : null);
        if ($port?->element) {
            return $port->element;
        }
        if ($order->latitude === null || $order->longitude === null) {
            return null;
        }

        return $this->ftth->nearbyNaps((float) $order->latitude, (float) $order->longitude, max(FtthSetting::current()->nearby_radius_m, 300), 1)->first();
    }

    /** Lo que muestra la pantalla: configuración, la NAP y sus puertos, otras NAP cercanas y la última revisión de esta orden. */
    public function forOrder(WorkOrder $order, User $user, ?int $napId = null): array
    {
        $mode = $this->mode();
        $nap = $mode === 'off' ? null : $this->target($order, $napId);
        $last = FtthNapCheck::with('element')->where('work_order_id', $order->id)->latest('id')->first();
        $near = $order->latitude !== null && $order->longitude !== null && $mode !== 'off'
            ? $this->ftth->nearbyNaps((float) $order->latitude, (float) $order->longitude, max(FtthSetting::current()->nearby_radius_m, 1000), 6) : collect();

        return [
            'mode' => $mode, 'fields' => OrderSetting::current()->napFields(), 'can_check' => self::canCheck($user, $order),
            'required' => $mode === 'required' && $nap !== null,
            'nap' => $nap ? $this->ftth->napRow($nap) + ['ports' => $this->ports($nap), 'checked_at' => $nap->checked_at?->format('d/m/Y h:i A')] : null,
            'others' => $near->reject(fn ($n) => $n->id === $nap?->id)->map(fn ($n) => ['id' => $n->id, 'label' => $n->label(), 'distance_m' => $n->distance_m])->values()->all(),
            'done' => $last ? ['nap' => $last->element?->label(), 'summary' => $last->summary(), 'at' => $last->created_at?->format('h:i A'),
                'differences' => count($last->discrepancies ?? [])] : null,
            'states' => FtthNapCheck::STATES, 'conditions' => FtthNapCheck::CONDITIONS,
        ];
    }

    /** Puertos de la NAP con lo registrado en el portal. */
    public function ports(FtthElement $nap): array
    {
        $active = FtthPort::active()->where('ftth_element_id', $nap->id)->get()->keyBy('port');
        $out = [];
        for ($p = 1; $p <= (int) $nap->total_ports; $p++) {
            $row = $active->get($p);
            $mark = $row && ! $row->nic && in_array($row->client_name, [FtthNapCheck::UNREGISTERED, FtthNapCheck::DAMAGED], true) ? $row->client_name : null;
            $out[] = [
                'port' => $p,
                'registered' => ! $row ? 'free' : ($mark === FtthNapCheck::DAMAGED ? 'damaged' : 'occupied'),
                'client' => $row && ! $mark ? trim(($row->nic ? $row->nic.' · ' : '').($row->client_name ?? '')) : null,
                'unregistered' => $mark === FtthNapCheck::UNREGISTERED,
            ];
        }

        return $out;
    }

    /**
     * Guarda la revisión del técnico.
     *
     * @param  array<int|string, string>  $ports  puerto → free | occupied | damaged
     */
    public function record(User $by, WorkOrder $order, FtthElement $nap, array $ports, ?string $condition, ?string $notes): FtthNapCheck
    {
        if (! self::canCheck($by, $order)) {
            throw new AccessControlException('Solo el técnico de la orden (en trabajo) o la oficina pueden actualizar la caja NAP.');
        }
        if ($this->mode() === 'off') {
            throw new AccessControlException('La actualización de cajas NAP está desactivada en Configuraciones.');
        }
        if ($nap->type !== 'nap' || ! $nap->total_ports) {
            throw new AccessControlException('Ese elemento no es una caja NAP con puertos.');
        }
        $fields = OrderSetting::current()->napFields();
        $reported = [];
        if (in_array('ports', $fields, true)) {
            for ($p = 1; $p <= $nap->total_ports; $p++) {
                $state = (string) ($ports[$p] ?? $ports[(string) $p] ?? '');
                if (! array_key_exists($state, FtthNapCheck::STATES)) {
                    throw new AccessControlException("Marque el puerto {$p}: libre, ocupado o dañado.");
                }
                $reported[$p] = $state;
            }
        }
        $condition = in_array('condition', $fields, true) && array_key_exists((string) $condition, FtthNapCheck::CONDITIONS) ? $condition : null;
        $notes = in_array('notes', $fields, true) && ($n = trim((string) $notes)) !== '' ? mb_substr($n, 0, 500) : null;

        return DB::transaction(function () use ($by, $order, $nap, $reported, $condition, $notes) {
            FtthElement::whereKey($nap->id)->lockForUpdate()->first();
            $diff = $this->applyPorts($by, $nap, $reported, 'Revisión de la caja en '.$order->code);
            $count = array_count_values($reported);
            $check = FtthNapCheck::create([
                'ftth_element_id' => $nap->id, 'work_order_id' => $order->id, 'user_id' => $by->id, 'reported_ports' => $reported ?: null,
                'free_count' => $count['free'] ?? 0, 'occupied_count' => $count['occupied'] ?? 0, 'damaged_count' => $count['damaged'] ?? 0,
                'condition' => $condition, 'notes' => $notes, 'discrepancies' => $diff ?: null,
            ]);
            $nap->forceFill(['checked_at' => now(), 'checked_by' => $by->id])->save();
            $this->audit->record('ftth.nap_checked', $by, $nap, null, ['check' => $check->id, 'order' => $order->code, 'differences' => count($diff)]);
            WorkOrderEvent::create(['work_order_id' => $order->id, 'user_id' => $by->id, 'type' => 'nap_checked',
                'comment' => 'Caja '.$nap->label().' actualizada: '.$check->summary().($notes ? ' · '.$notes : '')
                    .($diff ? ' · '.count($diff).' diferencia(s) para revisar en la oficina' : ''),
                'details' => ['ftth_element_id' => $nap->id, 'check' => $check->id]]);

            return $check;
        });
    }

    /**
     * Aplica lo que se vio en la caja (puerto → free | occupied | damaged). Marca o suelta los puertos sin cliente; los que el
     * portal tiene con un cliente y se vieron libres o dañados se devuelven como diferencias (nunca se sueltan solos).
     * 2.38 · también lo usa la aprobación de los reportes FTTH de los técnicos.
     *
     * @return list<array{port: int, registered: string, reported: string, ftth_port_id: int}>
     */
    public function applyPorts(User $by, FtthElement $nap, array $reported, string $note): array
    {
        $active = FtthPort::active()->where('ftth_element_id', $nap->id)->get()->keyBy('port');
        $diff = [];
        foreach ($reported as $p => $state) {
            if ($p < 1 || $p > (int) $nap->total_ports) {
                continue;
            }
            {
                $row = $active->get($p);
                $mark = $row && ! $row->nic && in_array($row->client_name, [FtthNapCheck::UNREGISTERED, FtthNapCheck::DAMAGED], true) ? $row->client_name : null;
                $want = ['occupied' => FtthNapCheck::UNREGISTERED, 'damaged' => FtthNapCheck::DAMAGED][$state] ?? null;
                if ($row && ! $mark) {
                    // puerto con cliente registrado: si el técnico lo ve libre o dañado, lo revisa la oficina
                    if ($state !== 'occupied') {
                        $diff[] = ['port' => $p, 'registered' => trim(($row->nic ? $row->nic.' · ' : '').($row->client_name ?? 'cliente')),
                            'reported' => $state, 'ftth_port_id' => $row->id];
                    }

                    continue;
                }
                if ($mark && $mark !== $want) {
                    $row->forceFill(['status' => 'released', 'active_key' => null, 'released_at' => now(), 'released_by' => $by->id,
                        'release_reason' => $note.': '.mb_strtolower(FtthNapCheck::STATES[$state])])->save();
                }
                if ($want && $mark !== $want) {
                    FtthPort::create(['ftth_element_id' => $nap->id, 'port' => $p, 'active_key' => FtthPort::key($nap->id, $p), 'status' => 'active',
                        'client_name' => $want, 'work_order_id' => null, 'notes' => $note, 'connected_at' => now(), 'connected_by' => $by->id]);
                }
            }
        }

        return $diff;
    }

    /** La oficina da por revisada una revisión con diferencias (después de liberar o corregir los puertos). */
    public function resolve(User $by, FtthNapCheck $check): void
    {
        if (! $by->hasPermission('ftth.manage')) {
            throw new AccessControlException('Solo la oficina revisa las diferencias de las cajas NAP.');
        }
        $check->forceFill(['resolved_at' => now(), 'resolved_by' => $by->id])->save();
        $this->audit->record('ftth.nap_check_resolved', $by, $check->element, null, ['check' => $check->id]);
    }

    /** ¿Falta la revisión obligatoria para completar esta orden? */
    public function missingFor(WorkOrder $order): bool
    {
        return $this->mode() === 'required' && $this->target($order) !== null
            && ! FtthNapCheck::where('work_order_id', $order->id)->exists();
    }
}
