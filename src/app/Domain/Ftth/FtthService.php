<?php

namespace App\Domain\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\FtthElement;
use App\Models\FtthLayer;
use App\Models\FtthPhoto;
use App\Models\FtthPort;
use App\Models\FtthProject;
use App\Models\FtthSetting;
use App\Models\FtthSplice;
use App\Models\FtthStrand;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 2.10 · Mapa FTTH: elementos, puertos de las NAP, factibilidad y datos del mapa. */
class FtthService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /* ------------------------------ elementos ------------------------------ */

    /**
     * @param  array<string, mixed>  $data  type, code, name, status, ftth_layer_id, color, total_ports, reserved_ports, splitter,
     *                                      service_radius_m, address, notes, latitude + longitude (puntos) o geometry (JSON)
     */
    public function saveElement(User $by, array $data, ?FtthElement $element = null): FtthElement
    {
        $type = (string) $data['type'];
        $geometryType = FtthElement::geometryFor($type);
        $geometry = null;
        $raw = $data['geometry'] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            $raw = json_decode($raw, true);
            if (! is_array($raw)) {
                throw new AccessControlException('La geometría no es válida.');
            }
        }
        if (is_array($raw) && $raw) {
            $geometryType ??= isset($raw[0]) && is_numeric($raw[0]) ? 'Point' : (isset($raw[0][0][0]) && is_array($raw[0][0]) ? 'Polygon' : 'LineString');
            $geometry = $raw;
        } elseif (in_array($geometryType, ['Point', null], true) && isset($data['latitude'], $data['longitude']) && $data['latitude'] !== '' && $data['longitude'] !== '') {
            $geometryType ??= 'Point';
            $geometry = [$data['latitude'], $data['longitude']];
        } elseif ($element && ($geometryType === null || $element->geometry_type === $geometryType)) {
            $geometryType = $element->geometry_type;
            $geometry = $element->geometry;
        }
        if ($geometry === null || $geometryType === null) {
            throw new AccessControlException($geometryType === 'Point' || $geometryType === null
                ? 'Indique la ubicación (latitud y longitud) o márquela en el mapa.'
                : 'Dibuje '.($geometryType === 'LineString' ? 'la ruta' : 'la zona').' en el mapa.');
        }
        try {
            $geometry = FtthElement::normalize($geometryType, $geometry);
        } catch (\InvalidArgumentException $e) {
            throw new AccessControlException($e->getMessage());
        }

        $hasPorts = $type === 'nap' || (int) ($data['total_ports'] ?? 0) > 0;
        $total = $hasPorts ? (int) ($data['total_ports'] ?? 0) : null;
        $reserved = $hasPorts ? (int) ($data['reserved_ports'] ?? 0) : 0;
        if ($hasPorts && $total < 1) {
            throw new AccessControlException('Indique cuántos puertos tiene la NAP.');
        }
        if ($reserved > (int) $total) {
            throw new AccessControlException('Los puertos de reserva no pueden ser más que el total.');
        }
        if ($element && $total !== null) {
            $highest = (int) $element->activePorts()->max('port');
            if ($highest > $total) {
                throw new AccessControlException("El puerto {$highest} está ocupado: la NAP no puede tener menos puertos.");
            }
        }
        if ($element && ! $hasPorts && $element->activePorts()->exists()) {
            throw new AccessControlException('Tiene clientes conectados: libere los puertos antes de cambiar el tipo.');
        }
        $code = isset($data['code']) && trim((string) $data['code']) !== '' ? mb_strtoupper(trim((string) $data['code'])) : null;
        if ($code && FtthElement::where('code', $code)->when($element, fn ($q) => $q->whereKeyNot($element->id))->exists()) {
            throw new AccessControlException("Ya existe un elemento con el código {$code}.");
        }

        return DB::transaction(function () use ($by, $data, $element, $type, $geometryType, $geometry, $total, $reserved, $code) {
            $before = $element?->only(array_merge(['type', 'code', 'name', 'status', 'geometry', 'total_ports', 'reserved_ports'], FtthElement::TECH));
            $element ??= new FtthElement(['created_by' => $by->id]);
            $element->fill([
                'type' => $type, 'code' => $code, 'name' => $this->clean($data['name'] ?? null, 190),
                'status' => $data['status'] ?? 'active', 'ftth_layer_id' => $data['ftth_layer_id'] ?? null,
                'color' => $this->color($data['color'] ?? null), 'geometry_type' => $geometryType, 'geometry' => $geometry,
                'total_ports' => $total, 'reserved_ports' => $reserved, 'splitter' => $this->clean($data['splitter'] ?? null, 40),
                'service_radius_m' => ($data['service_radius_m'] ?? null) ? (int) $data['service_radius_m'] : null,
                'address' => $this->clean($data['address'] ?? null, 500), 'notes' => $this->clean($data['notes'] ?? null, 5000),
                'updated_by' => $by->id,
            ] + FtthElement::derived($geometryType, $geometry));
            // 2.16 · datos técnicos (solo si vienen en el formulario; la importación KML no los toca)
            foreach (FtthElement::TECH as $f) {
                if (array_key_exists($f, $data)) {
                    $v = $data[$f];
                    $element->{$f} = $v === '' || $v === null ? null : (in_array($f, ['brand', 'model', 'datasheet_url', 'street'], true) ? $this->clean((string) $v, $f === 'street' ? 160 : 300) : $v);
                }
            }
            $this->applyFeeder($element);
            $this->applyStrand($element);
            if ($element->parent_id && $element->exists && (int) $element->parent_id === (int) $element->id) {
                throw new AccessControlException('Un elemento no se alimenta de sí mismo.');
            }
            $element->save();
            $this->audit->record($before ? 'ftth.element_updated' : 'ftth.element_created', $by, $element, $before,
                $element->only(array_merge(['type', 'code', 'name', 'status', 'geometry', 'total_ports', 'reserved_ports'], FtthElement::TECH)));

            return $element;
        });
    }

    /**
     * 2.40 · Troncales: un tramo de nivel «alimentación» puede indicar su troncal (F1…Fn, según los ajustes);
     * entonces lleva los hilos de esa troncal. Fuera del nivel troncal no lleva número de troncal.
     */
    /**
     * 2.41 · Cada NAP y cada splitter lleva el hilo (color) que lo alimenta. Si no se elige, se asigna el primero libre
     * entre los que cuelgan del mismo elemento (o, si no cuelga de ninguno, del mismo despliegue). Dos hermanos no
     * pueden usar el mismo hilo.
     */
    private function applyStrand(FtthElement $element): void
    {
        if (! in_array($element->type, FtthElement::STRAND_TYPES, true)) {
            $element->strand_no = null;

            return;
        }

        $siblings = $this->strandSiblings($element);

        if ($siblings === null) {
            return;   // sin padre ni despliegue: se queda como lo dejaron
        }

        $taken = $siblings->pluck('strand_no', 'id')->filter()->map(fn ($n) => (int) $n);

        if ($element->strand_no) {
            $other = $siblings->first(fn (FtthElement $s) => (int) $s->strand_no === (int) $element->strand_no);

            if ($other) {
                [$name] = FtthElement::fiberColor((int) $element->strand_no);
                throw new AccessControlException("El hilo {$element->strand_no} ({$name}) ya alimenta a {$other->label()}: elija otro.");
            }

            return;
        }

        $n = 1;
        while ($taken->contains($n)) {
            $n++;
        }
        $element->strand_no = $n;
    }

    /** Asigna el hilo después de guardar (cuando el despliegue o el padre se fijan aparte, como al registrar desde el mapa). */
    public function assignStrand(FtthElement $element): void
    {
        if (in_array($element->type, FtthElement::STRAND_TYPES, true) && ! $element->strand_no) {
            $this->applyStrand($element);
            if ($element->isDirty('strand_no')) {
                $element->save();
            }
        }
    }

    /** Los que comparten padre (o despliegue) con el elemento y llevan hilo; null si no hay con quién comparar. */
    public function strandSiblings(FtthElement $element): ?Collection
    {
        if (! $element->parent_id && ! $element->ftth_project_id) {
            return null;
        }

        return FtthElement::query()->whereIn('type', FtthElement::STRAND_TYPES)
            ->when($element->exists, fn ($q) => $q->whereKeyNot($element->id))
            ->when($element->parent_id,
                fn ($q) => $q->where('parent_id', $element->parent_id),
                fn ($q) => $q->whereNull('parent_id')->where('ftth_project_id', $element->ftth_project_id))
            ->whereNotNull('strand_no')->get();
    }

    private function applyFeeder(FtthElement $element): void
    {
        if ($element->type !== 'cable' || $element->network_level !== 'feeder') {
            $element->feeder_no = null;

            return;
        }

        if (! $element->feeder_no) {
            return;
        }

        $feeders = FtthSetting::current()->feederList();
        $feeder = $feeders[(int) $element->feeder_no] ?? null;

        if (! $feeder) {
            throw new AccessControlException($feeders === []
                ? 'Primero indique en Ajustes del mapa cuántas troncales (feeder) hay y cuántos hilos tiene cada una.'
                : 'La troncal '.$element->feeder_no.' no existe: hay '.count($feeders).' troncal(es) configurada(s).');
        }

        $element->fiber_count = $feeder['strands'];
    }

    public function deleteElement(User $by, FtthElement $element): void
    {
        if ($element->activePorts()->exists()) {
            throw new AccessControlException('Tiene clientes conectados: libere los puertos antes de quitarla.');
        }
        DB::transaction(function () use ($by, $element) {
            $this->audit->record('ftth.element_deleted', $by, $element, $element->only(['type', 'code', 'name', 'geometry']), null);
            $photos = FtthPhoto::where('ftth_element_id', $element->id)->pluck('path')->all();
            $element->delete();
            // 2.25 · las fotos del elemento se borran con él
            DB::afterCommit(fn () => Storage::disk('local')->delete($photos));
        });
    }

    /** Quita una capa; con $withElements también sus elementos (si ninguno tiene clientes conectados). */
    public function deleteLayer(User $by, FtthLayer $layer, bool $withElements): int
    {
        if ($withElements && FtthPort::active()->whereIn('ftth_element_id', $layer->elements()->select('id'))->exists()) {
            throw new AccessControlException('Hay NAP de esta capa con clientes conectados: libere esos puertos o quite la capa sin sus elementos.');
        }

        return DB::transaction(function () use ($by, $layer, $withElements) {
            $n = $withElements ? $layer->elements()->delete() : 0;
            $this->audit->record('ftth.layer_deleted', $by, $layer, $layer->only(['name']), ['elements_deleted' => $n]);
            $layer->delete();

            return $n;
        });
    }

    /* ------------------------------ puertos ------------------------------ */

    /**
     * Conecta un cliente a un puerto de una NAP. Si el cliente (por NIC) o la orden ya estaban en otro puerto, ese se libera.
     *
     * @param  bool  $office  la oficina puede usar los puertos de reserva; el técnico no
     */
    public function connect(User $by, FtthElement $nap, int $port, ?string $nic, ?string $clientName, ?WorkOrder $order = null, ?string $notes = null, bool $office = false): FtthPort
    {
        $nic = $this->clean($nic ?? $order?->nic, 60);
        $clientName = $this->clean($clientName ?? $order?->client_name, 190);
        if (! $nic && ! $clientName) {
            throw new AccessControlException('Indique el NIC o el nombre del cliente.');
        }

        return DB::transaction(function () use ($by, $nap, $port, $nic, $clientName, $order, $notes, $office) {
            $nap = FtthElement::whereKey($nap->id)->lockForUpdate()->firstOrFail();
            if (! $nap->hasPorts() || ! $nap->total_ports) {
                throw new AccessControlException('Ese elemento no tiene puertos.');
            }
            if ($nap->status === 'retired') {
                throw new AccessControlException('Esa NAP está retirada.');
            }
            if ($port < 1 || $port > $nap->total_ports) {
                throw new AccessControlException("La NAP {$nap->label()} tiene puertos del 1 al {$nap->total_ports}.");
            }
            $taken = FtthPort::active()->where('ftth_element_id', $nap->id)->where('port', $port)->first();
            if ($taken) {
                if (($nic && $taken->nic === $nic) || ($order && $taken->work_order_id === $order->id)) {
                    return $taken;
                }
                throw new AccessControlException("El puerto {$port} ya está ocupado (".($taken->nic ?: $taken->client_name).').');
            }
            $moving = FtthPort::active()
                ->where(fn ($q) => $q->when($nic, fn ($q) => $q->where('nic', $nic))
                    ->when($order, fn ($q) => $q->orWhere('work_order_id', $order->id))
                    ->when(! $nic && ! $order, fn ($q) => $q->whereRaw('1 = 0')))
                ->get();
            $usedHere = FtthPort::active()->where('ftth_element_id', $nap->id)->count() - $moving->where('ftth_element_id', $nap->id)->count();
            if (! $office && $usedHere >= $nap->total_ports - $nap->reserved_ports) {
                throw new AccessControlException('En esa NAP solo quedan puertos de reserva: los asigna la oficina.');
            }
            $label = $nap->label().', puerto '.$port;
            foreach ($moving as $old) {
                $this->closePort($by, $old, 'Cambio a '.$label);
            }
            $row = FtthPort::create([
                'ftth_element_id' => $nap->id, 'port' => $port, 'active_key' => FtthPort::key($nap->id, $port),
                'nic' => $nic, 'client_name' => $clientName, 'work_order_id' => $order?->id, 'status' => 'active',
                'notes' => $this->clean($notes, 500), 'connected_at' => now(), 'connected_by' => $by->id,
            ]);
            $this->audit->record('ftth.port_connected', $by, $row, null, $row->only(['ftth_element_id', 'port', 'nic', 'client_name', 'work_order_id']));
            if ($order) {
                WorkOrderEvent::create(['work_order_id' => $order->id, 'user_id' => $by->id, 'type' => 'ftth_connected',
                    'comment' => 'Conectado a '.$label.'.', 'details' => ['ftth_element_id' => $nap->id, 'port' => $port]]);
            }

            return $row;
        });
    }

    public function release(User $by, FtthPort $port, string $reason): void
    {
        if ($port->status !== 'active') {
            throw new AccessControlException('Ese puerto ya estaba libre.');
        }
        DB::transaction(fn () => $this->closePort($by, $port, $reason));
    }

    private function closePort(User $by, FtthPort $port, string $reason): void
    {
        $port->forceFill(['status' => 'released', 'active_key' => null, 'released_at' => now(), 'released_by' => $by->id,
            'release_reason' => mb_substr($reason, 0, 255)])->save();
        $this->audit->record('ftth.port_released', $by, $port, ['status' => 'active'], ['status' => 'released'], $reason);
        if ($port->work_order_id) {
            WorkOrderEvent::create(['work_order_id' => $port->work_order_id, 'user_id' => $by->id, 'type' => 'ftth_released',
                'comment' => 'Puerto '.$port->port.' de '.($port->element?->label() ?? 'la NAP').' liberado: '.$reason]);
        }
    }

    /** ¿Puede conectar o cambiar la NAP del cliente de esta orden? Oficina (ftth.manage) siempre; el técnico asignado, en trabajo. */
    public static function canConnectOrder(User $user, WorkOrder $order): bool
    {
        if ($user->hasPermission('ftth.manage')) {
            return true;
        }

        return $order->status === 'in_progress' && $user->hasPermission('orders.own') && $user->employee_id
            && $order->hasWorker($user->employee_id);
    }

    /**
     * Lo que se muestra de la red en una orden: la conexión actual y las NAP cerca del cliente (o del punto indicado).
     *
     * @return array<string, mixed>
     */
    public function forOrder(WorkOrder $order, User $user, ?float $lat = null, ?float $lng = null): array
    {
        $office = $user->hasPermission('ftth.manage');
        $port = $order->ftthPort()->with('element')->first()
            ?? ($order->nic ? FtthPort::active()->with('element')->where('nic', $order->nic)->latest('id')->first() : null);
        $lat ??= $order->latitude !== null ? (float) $order->latitude : null;
        $lng ??= $order->longitude !== null ? (float) $order->longitude : null;
        $naps = $lat !== null && $lng !== null ? $this->nearbyNaps($lat, $lng, max(FtthSetting::current()->nearby_radius_m, 1000)) : collect();

        return [
            'can_connect' => self::canConnectOrder($user, $order),
            'connection' => $port ? [
                'id' => $port->id, 'port' => $port->port, 'nic' => $port->nic, 'client_name' => $port->client_name,
                'nap' => $port->element ? $this->napRow($port->element) : null, 'connected_at' => $port->connected_at?->toIso8601String(),
                'same_order' => $port->work_order_id === $order->id,
            ] : null,
            'from' => $lat !== null ? ['latitude' => $lat, 'longitude' => $lng] : null,
            'naps' => $naps->map(fn ($n) => $this->napRow($n) + ['free_list' => $this->freePortNumbers($n, $office)])->all(),
        ];
    }

    /* ------------------------------ factibilidad ------------------------------ */

    /**
     * NAP activas o proyectadas cerca de un punto, de la más cercana a la más lejana.
     *
     * @return Collection<int, FtthElement> con ->distance_m
     */
    public function nearbyNaps(float $lat, float $lng, int $radius = 1000, int $limit = 8): Collection
    {
        $dLat = $radius / 111320;
        $dLng = $radius / (111320 * max(0.01, cos(deg2rad($lat))));

        return FtthElement::query()->where('type', 'nap')->where('status', '!=', 'retired')
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->withCount(['ports as used_ports_count' => fn ($q) => $q->where('status', 'active')])->get()
            ->each(fn (FtthElement $e) => $e->distance_m = (int) round(FtthElement::distance($lat, $lng, (float) $e->latitude, (float) $e->longitude)))
            ->filter(fn (FtthElement $e) => $e->distance_m <= $radius)
            ->sortBy('distance_m')->take($limit)->values();
    }

    /**
     * ¿Se le puede dar servicio a este punto?
     * available: una NAP en servicio con puertos libres lo cubre (dentro de su radio).
     * coverage: está en una zona de cobertura, pero ninguna NAP libre lo alcanza.
     * nearby: hay NAP cerca (radio de cercanía), pero fuera de su radio o sin puertos.
     * outside: no hay red cerca.
     *
     * @return array<string, mixed>
     */
    public function feasibility(float $lat, float $lng): array
    {
        $settings = FtthSetting::current();
        $radius = max($settings->nearby_radius_m, 1000);
        $naps = $this->nearbyNaps($lat, $lng, $radius);
        $zones = FtthElement::query()->where('type', 'cobertura')->where('status', '!=', 'retired')
            ->where('min_lat', '<=', $lat)->where('max_lat', '>=', $lat)->where('min_lng', '<=', $lng)->where('max_lng', '>=', $lng)
            ->get()->filter(fn (FtthElement $z) => $z->contains($lat, $lng))->values();
        $serving = $naps->first(fn (FtthElement $n) => $n->status === 'active' && $n->freePorts() > 0 && $n->distance_m <= $n->serviceRadius());
        $status = $serving ? 'available' : ($zones->isNotEmpty() ? 'coverage' : ($naps->contains(fn ($n) => $n->distance_m <= $settings->nearby_radius_m) ? 'nearby' : 'outside'));

        return [
            'status' => $status,
            'available' => $status === 'available',
            'message' => match ($status) {
                'available' => 'Hay servicio: la NAP '.$serving->label().' está a '.$serving->distance_m.' m y tiene '.$serving->freePorts().' puerto(s) libre(s).',
                'coverage' => 'Está dentro de una zona de cobertura, pero ninguna NAP con puertos libres lo alcanza: debe validarlo un técnico.',
                'nearby' => 'Hay red cerca, pero fuera del alcance de las NAP o sin puertos libres: debe validarlo un técnico.',
                default => 'No hay red FTTH registrada cerca de ese punto.',
            },
            'latitude' => $lat, 'longitude' => $lng,
            'best' => $serving ? $this->napRow($serving) : null,
            'coverage' => $zones->map(fn ($z) => ['id' => $z->id, 'name' => $z->label()])->all(),
            'naps' => $naps->map(fn ($n) => $this->napRow($n))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function napRow(FtthElement $n): array
    {
        return [
            'id' => $n->id, 'code' => $n->code, 'name' => $n->name, 'label' => $n->label(), 'status' => $n->status,
            'latitude' => $n->latitude, 'longitude' => $n->longitude, 'distance_m' => $n->distance_m ?? null,
            'total_ports' => $n->total_ports, 'reserved_ports' => $n->reserved_ports, 'used_ports' => $n->usedPorts(),
            'free_ports' => $n->freePorts(), 'state' => $n->portState(), 'splitter' => $n->splitter,
            'service_radius_m' => $n->serviceRadius(), 'within_radius' => isset($n->distance_m) ? $n->distance_m <= $n->serviceRadius() : null,
            'address' => $n->address,
            'directions_url' => 'https://www.google.com/maps/dir/?api=1&destination='.$n->latitude.','.$n->longitude,
        ];
    }

    /** Puertos libres de una NAP (sin los de reserva si $office es falso: se ofrecen los más bajos). */
    public function freePortNumbers(FtthElement $nap, bool $office = false): array
    {
        if (! $nap->total_ports) {
            return [];
        }
        $used = FtthPort::active()->where('ftth_element_id', $nap->id)->pluck('port')->all();
        $free = array_values(array_diff(range(1, $nap->total_ports), $used));
        if (! $office) {
            $allowed = max(0, $nap->total_ports - $nap->reserved_ports - count($used));
            $free = array_slice($free, 0, $allowed);
        }

        return $free;
    }

    /* ------------------------------ mapa ------------------------------ */

    /** Todo lo que dibuja el mapa, en formato compacto. */
    public function mapData(): array
    {
        $layers = FtthLayer::orderBy('name')->get();

        return [
            'layers' => $layers->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'color' => $l->color, 'visible' => $l->visible])->values(),
            'types' => collect(FtthElement::TYPES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'color' => FtthElement::COLORS[$key]])->values(),
            'elements' => FtthElement::query()
                ->withCount(['ports as used_ports_count' => fn ($q) => $q->where('status', 'active')])
                ->get(['id', 'ftth_layer_id', 'type', 'code', 'name', 'geometry_type', 'geometry', 'color', 'status', 'total_ports', 'reserved_ports', 'splitter', 'length_m', 'created_by',
                    'network_level', 'feeder_no', 'strand_no', 'fiber_count', 'street', 'address', 'parent_id', 'from_element_id', 'to_element_id', 'ftth_project_id'])
                ->map(fn (FtthElement $e) => [
                    'id' => $e->id, 'l' => $e->ftth_layer_id, 't' => $e->type, 'n' => $e->label(), 's' => $e->status,
                    'g' => $e->geometry_type, 'c' => $e->geometry, 'k' => $e->color,
                    'p' => $e->total_ports ? [$e->usedPorts(), $e->total_ports, $e->reserved_ports, $e->portState()] : null,
                    'sp' => $e->splitter, 'm' => $e->length_m, 'cd' => $e->code, 'cb' => $e->created_by,
                    // 2.40 · nivel, troncal, hilos, calle, de quién se alimenta, extremos del tramo y fase (proyecto)
                    'lv' => $e->network_level, 'f' => $e->feeder_no, 'hn' => $e->strand_no, 'fb' => $e->fiber_count, 'st' => $e->streetName(),
                    'pa' => $e->parent_id, 'a' => $e->from_element_id, 'b' => $e->to_element_id, 'pj' => $e->ftth_project_id,
                ])->values(),
            // 2.40 · troncales, fases, empalmes (para seguir un hilo) y estado de cada hilo por tramo (una letra por hilo)
            'feeders' => array_values(FtthSetting::current()->feederList()),
            'projects' => FtthProject::orderBy('name')->get(['id', 'code', 'name', 'status'])
                ->map(fn ($p) => ['id' => $p->id, 'n' => trim(($p->code ? $p->code.' · ' : '').$p->name), 's' => $p->status])->values(),
            'splices' => FtthSplice::query()->get(['ftth_element_id', 'kind', 'in_cable_id', 'in_strand', 'out_cable_id', 'out_strand'])
                ->map(fn ($x) => [$x->ftth_element_id, $x->in_cable_id, $x->in_strand, $x->out_cable_id, $x->out_strand, $x->kind])->values(),
            'strands' => FtthStrand::query()->orderBy('cable_id')->orderBy('number')->get(['cable_id', 'number', 'status', 'destination'])
                ->groupBy('cable_id')->map(fn ($g) => $g->map(fn ($x) => [$x->number, substr((string) $x->status, 0, 1), $x->destination])->values()),
        ];
    }

    private function clean(mixed $v, int $max): ?string
    {
        $v = is_string($v) ? trim($v) : null;

        return $v === null || $v === '' ? null : mb_substr($v, 0, $max);
    }

    private function color(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : null;
    }
}
