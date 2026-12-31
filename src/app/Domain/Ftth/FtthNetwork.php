<?php

namespace App\Domain\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\FtthElement;
use App\Models\FtthPhoto;
use App\Models\FtthProject;
use App\Models\FtthSplice;
use App\Models\FtthStrand;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 2.25 · Documentación de la red FTTH: registro rápido (icono + GPS o clic; fibra con su ruta enganchada a los postes),
 * hilos con su código de colores, empalmes, fotos, despliegues, resumen, materiales y diagrama.
 */
class FtthNetwork
{
    /** Metros para enganchar un punto de la ruta a un poste ya registrado. */
    public const SNAP_M = 12;

    /** Metros para reconocer la caja / ODF / central donde empieza o termina una fibra. */
    public const END_M = 25;

    public function __construct(private readonly FtthService $ftth, private readonly AuditLogger $audit) {}

    /* ------------------------------------------------------------------ registro */

    /**
     * Registra un elemento desde el editor (web o app).
     *
     * @param  array<string, mixed>  $data  type, project_id, code, name, status, notes, … ; unidad: latitude, longitude, accuracy, captured_with;
     *                                      fibra: points [[lat,lng],…], snap (bool), create_poles (bool), cable_type, fiber_count, slack_m
     */
    public function register(User $by, array $data): FtthElement
    {
        $type = (string) ($data['type'] ?? '');
        if (! array_key_exists($type, FtthElement::TYPES) || $type === 'cobertura') {
            throw new AccessControlException('Elija qué va a registrar.');
        }
        $project = ! empty($data['project_id']) ? FtthProject::find((int) $data['project_id']) : null;
        $fields = array_intersect_key($data, array_flip(['type', 'code', 'name', 'status', 'notes', 'address', 'total_ports', 'reserved_ports',
            'splitter', 'network_level', 'parent_id', 'brand', 'model', 'cable_type', 'fiber_count', 'slack_m', 'splice_capacity', 'mounting', 'installed_at']));
        $fields['status'] ??= 'active';

        return DB::transaction(fn () => $this->doRegister($by, $type, $fields, $project, $data));
    }

    private function doRegister(User $by, string $type, array $fields, ?FtthProject $project, array $data): FtthElement
    {
        $poles = null;
        if ($type === 'cable') {
            if (empty($data['fiber_count'])) {
                throw new AccessControlException('Indique cuántos hilos tiene la fibra.');
            }
            [$geometry, $poles] = $this->snapRoute($by, (array) ($data['points'] ?? []), (bool) ($data['snap'] ?? true),
                (bool) ($data['create_poles'] ?? false), $project, isset($data['snap_m']) && is_numeric($data['snap_m']) ? (float) $data['snap_m'] : null);
            $fields['geometry'] = json_encode($geometry);
        } else {
            if (! isset($data['latitude'], $data['longitude']) || ! is_numeric($data['latitude']) || ! is_numeric($data['longitude'])) {
                throw new AccessControlException('Marque la ubicación: con el GPS o tocando el mapa.');
            }
            $fields['latitude'] = $data['latitude'];
            $fields['longitude'] = $data['longitude'];
            if ($type === 'nap' && empty($fields['total_ports'])) {
                $fields['total_ports'] = 16;
            }
        }

        return (function () use ($by, $fields, $type, $project, $poles, $data) {
            $element = $this->ftth->saveElement($by, $fields);
            $extra = ['ftth_project_id' => $project?->id, 'captured_with' => in_array($data['captured_with'] ?? null, ['gps', 'mapa'], true) ? $data['captured_with'] : 'mapa'];
            if (isset($data['accuracy']) && is_numeric($data['accuracy'])) {
                $extra['gps_accuracy_m'] = max(0, min(65000, (int) round((float) $data['accuracy'])));
            }
            if ($type === 'cable') {
                [$from, $to] = $this->ends($element->geometry);
                $extra += ['poles' => $poles ?: null, 'from_element_id' => $from?->id, 'to_element_id' => $to?->id];
                if (! $element->parent_id && $from) {
                    $extra['parent_id'] = $from->id;
                }
            }
            $element->forceFill($extra)->save();
            if ($type === 'cable') {
                $this->ensureStrands($element);
            }
            $this->ftth->assignStrand($element);   // 2.41 · NAP o splitter del despliegue: su hilo (color)

            return $element->fresh();
        })();
    }

    /**
     * Engancha la ruta a los postes registrados (a menos de SNAP_M metros); si se pide, crea un poste en cada punto suelto.
     *
     * @return array{0: list<array{0: float, 1: float}>, 1: list<int>}
     */
    public function snapRoute(User $by, array $points, bool $snap, bool $createPoles, ?FtthProject $project = null, ?float $snapM = null): array
    {
        $snapM = $snapM !== null ? max(1.0, min(25.0, $snapM)) : (float) self::SNAP_M;
        $pts = [];
        foreach ($points as $p) {
            if (is_array($p) && isset($p[0], $p[1]) && is_numeric($p[0]) && is_numeric($p[1])) {
                $pts[] = [(float) $p[0], (float) $p[1]];
            }
        }
        if (count($pts) < 2) {
            throw new AccessControlException('Marque al menos dos puntos de la ruta (inicio y final).');
        }
        if (count($pts) > 2000) {
            throw new AccessControlException('La ruta tiene demasiados puntos: divídala en tramos.');
        }
        $route = [];
        $poles = [];
        $candidates = $snap || $createPoles ? $this->polesNear($pts) : collect();
        // el inicio y el final que caen en una caja / ODF / central no llevan poste nuevo
        [$startBox, $endBox] = $createPoles ? $this->ends([$pts[0], $pts[count($pts) - 1]]) : [null, null];
        $last = count($pts) - 1;
        foreach ($pts as $i => [$lat, $lng]) {
            $pole = $snap ? $this->nearest($candidates, $lat, $lng, $snapM) : null;
            if (! $pole && $createPoles && ! ($i === 0 && $startBox) && ! ($i === $last && $endBox)) {
                $pole = $this->ftth->saveElement($by, ['type' => 'poste', 'status' => 'active', 'latitude' => $lat, 'longitude' => $lng]);
                $pole->forceFill(['ftth_project_id' => $project?->id, 'captured_with' => 'mapa'])->save();
                $candidates->push($pole);
            }
            if ($pole) {
                $route[] = [(float) $pole->latitude, (float) $pole->longitude];
                if (end($poles) !== $pole->id) {
                    $poles[] = $pole->id;
                }
            } else {
                $route[] = [$lat, $lng];
            }
        }
        // dos puntos seguidos en el mismo poste no suman distancia
        $clean = [];
        foreach ($route as $p) {
            if (! $clean || $clean[count($clean) - 1] !== $p) {
                $clean[] = $p;
            }
        }
        if (count($clean) < 2) {
            throw new AccessControlException('El inicio y el final de la ruta quedaron en el mismo poste.');
        }

        return [$clean, $poles];
    }

    private function polesNear(array $pts): Collection
    {
        $lats = array_column($pts, 0);
        $lngs = array_column($pts, 1);
        $pad = 0.0004;   // ~45 m

        return FtthElement::where('type', 'poste')->where('geometry_type', 'Point')->where('status', '<>', 'retired')
            ->whereBetween('latitude', [min($lats) - $pad, max($lats) + $pad])->whereBetween('longitude', [min($lngs) - $pad, max($lngs) + $pad])
            ->get(['id', 'latitude', 'longitude', 'code']);
    }

    private function nearest(Collection $items, float $lat, float $lng, float $max): ?FtthElement
    {
        $best = null;
        $bestD = $max;
        foreach ($items as $e) {
            $d = FtthElement::distance($lat, $lng, (float) $e->latitude, (float) $e->longitude);
            if ($d <= $bestD) {
                $best = $e;
                $bestD = $d;
            }
        }

        return $best;
    }

    /* ------------------------------------------------------------------ 2.26 · editar, mover y quitar desde el editor */

    /** ftth.manage: todo; ftth.register: solo lo que esa persona registró. */
    public function canEdit(User $user, FtthElement $element): bool
    {
        return $user->hasPermission('ftth.manage')
            || ($user->hasPermission('ftth.register') && $element->created_by !== null && (int) $element->created_by === (int) $user->id);
    }

    /** Campos que se pueden cambiar desde el popup del editor. */
    public const EDITABLE = ['code', 'name', 'status', 'notes', 'address', 'total_ports', 'reserved_ports', 'splitter', 'network_level',
        'brand', 'model', 'cable_type', 'fiber_count', 'slack_m', 'splice_capacity', 'mounting', 'ftth_project_id', 'parent_id', 'feeder_no', 'strand_no', 'street'];

    /** Cambia los datos (no la ubicación) conservando todo lo demás. */
    public function updateProps(User $by, FtthElement $element, array $changes): FtthElement
    {
        $this->authorizeEdit($by, $element);
        $data = $this->baseData($element);
        foreach (self::EDITABLE as $f) {
            if (array_key_exists($f, $changes)) {
                $data[$f] = $changes[$f];
            }
        }
        if (! $element->isCable()) {
            foreach (['cable_type', 'fiber_count'] as $f) {
                unset($data[$f]);
            }
        } elseif (empty($data['fiber_count'])) {
            throw new AccessControlException('Indique cuántos hilos tiene la fibra.');
        }

        return DB::transaction(function () use ($by, $element, $data) {
            $saved = $this->ftth->saveElement($by, $data, $element);
            if ($saved->isCable()) {
                $this->ensureStrands($saved);
            }

            return $saved->fresh();
        });
    }

    /**
     * Mueve un punto (lat/lng) o cambia la ruta de una fibra (points). Si el punto es un poste, las fibras que pasan por él se
     * mueven con él.
     */
    public function move(User $by, FtthElement $element, ?float $lat, ?float $lng, ?array $points = null): FtthElement
    {
        $this->authorizeEdit($by, $element);
        $data = $this->baseData($element);
        if ($element->geometry_type === 'Point') {
            if ($lat === null || $lng === null) {
                throw new AccessControlException('Indique la nueva ubicación.');
            }
            $data['geometry'] = json_encode([$lat, $lng]);
        } elseif ($element->geometry_type === 'LineString') {
            $pts = array_values(array_filter((array) $points, fn ($p) => is_array($p) && isset($p[0], $p[1]) && is_numeric($p[0]) && is_numeric($p[1])));
            if (count($pts) < 2) {
                throw new AccessControlException('La ruta necesita al menos dos puntos.');
            }
            $data['geometry'] = json_encode(array_map(fn ($p) => [(float) $p[0], (float) $p[1]], $pts));
        } else {
            throw new AccessControlException('Las zonas se cambian desde el mapa FTTH.');
        }
        $old = $element->geometry;

        return DB::transaction(function () use ($by, $element, $data, $old) {
            $saved = $this->ftth->saveElement($by, $data, $element);
            if ($saved->type === 'poste' && is_array($old)) {
                $this->dragCables($by, $saved, $old);
            } elseif ($saved->geometry_type === 'Point') {
                $this->dragCableEnds($by, $saved);   // 2.53 · las fibras que llegan al elemento lo siguen
            }
            if ($saved->isCable()) {
                [$from, $to] = $this->ends($saved->geometry);
                $saved->forceFill(['from_element_id' => $from?->id, 'to_element_id' => $to?->id])->save();
            }

            return $saved->fresh();
        });
    }

    /** Quita el elemento (las fotos, hilos y empalmes se van con él). */
    public function remove(User $by, FtthElement $element): void
    {
        $this->authorizeEdit($by, $element);
        $this->ftth->deleteElement($by, $element);
    }

    /**
     * Registra varios a la vez (modo grabar): todos o ninguno.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<FtthElement>
     */
    public function registerMany(User $by, array $items): array
    {
        return DB::transaction(function () use ($by, $items) {
            $out = [];
            foreach (array_values($items) as $i => $item) {
                try {
                    $out[] = $this->register($by, $item);
                } catch (AccessControlException $e) {
                    $what = trim((string) ($item['code'] ?? '')) ?: (FtthElement::TYPES[$item['type'] ?? ''] ?? 'Elemento');
                    throw new AccessControlException('#'.($i + 1).' ('.$what.'): '.$e->getMessage());
                }
            }

            return $out;
        });
    }

    private function authorizeEdit(User $by, FtthElement $element): void
    {
        if (! $this->canEdit($by, $element)) {
            throw new AccessControlException('Solo puede cambiar o quitar lo que usted registró.');
        }
    }

    /** Lo que saveElement() necesita para no perder nada al guardar. */
    private function baseData(FtthElement $element): array
    {
        return $element->only(array_merge(['type', 'code', 'name', 'status', 'ftth_layer_id', 'color', 'total_ports', 'reserved_ports',
            'splitter', 'service_radius_m', 'address', 'notes'], FtthElement::TECH));
    }

    /** 2.53 · Las fibras que empiezan o terminan en el elemento mueven ese extremo con él. */
    private function dragCableEnds(User $by, FtthElement $el): void
    {
        $cables = FtthElement::where('type', 'cable')->where(fn ($q) => $q->where('from_element_id', $el->id)->orWhere('to_element_id', $el->id))->get();
        foreach ($cables as $c) {
            $geo = array_values((array) $c->geometry);
            if (count($geo) < 2) {
                continue;
            }
            if ((int) $c->from_element_id === $el->id) {
                $geo[0] = [(float) $el->latitude, (float) $el->longitude];
            }
            if ((int) $c->to_element_id === $el->id) {
                $geo[count($geo) - 1] = [(float) $el->latitude, (float) $el->longitude];
            }
            $data = $this->baseData($c);
            $data['geometry'] = json_encode($geo);
            $from = $c->from_element_id;
            $to = $c->to_element_id;
            $saved = $this->ftth->saveElement($by, $data, $c);
            $saved->forceFill(['from_element_id' => $from, 'to_element_id' => $to])->save();   // los extremos no se vuelven a adivinar
        }
    }

    /**
     * 2.53 · Conecta dos elementos con una fibra en línea recta (desde el Dashboard, arrastrando con el mouse).
     * La ruta por los postes se puede ajustar después en el Mapa de red.
     */
    public function connect(User $by, FtthElement $a, FtthElement $b, array $data = []): FtthElement
    {
        if ($a->id === $b->id) {
            throw new AccessControlException('Elija dos elementos distintos.');
        }
        foreach ([$a, $b] as $e) {
            if ($e->geometry_type !== 'Point' || $e->latitude === null || $e->isCable()) {
                throw new AccessControlException('Solo se conectan elementos con ubicación (cajas, NAP, ODF, splitters, clientes…).');
            }
        }
        $exists = FtthElement::where('type', 'cable')->where(fn ($q) => $q->where(fn ($w) => $w->where('from_element_id', $a->id)->where('to_element_id', $b->id))
            ->orWhere(fn ($w) => $w->where('from_element_id', $b->id)->where('to_element_id', $a->id)))->exists();
        if ($exists && empty($data['allow_parallel'])) {
            throw new AccessControlException('Esos dos elementos ya están conectados con una fibra.');
        }

        return DB::transaction(function () use ($by, $a, $b, $data) {
            $cable = $this->register($by, array_filter([
                'type' => 'cable', 'points' => [[(float) $a->latitude, (float) $a->longitude], [(float) $b->latitude, (float) $b->longitude]],
                'snap' => false, 'create_poles' => false, 'project_id' => $data['project_id'] ?? $a->ftth_project_id,
                'code' => $data['code'] ?? null, 'name' => $data['name'] ?? null, 'cable_type' => $data['cable_type'] ?? null,
                'fiber_count' => $data['fiber_count'] ?? null, 'network_level' => $data['network_level'] ?? null, 'status' => $data['status'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''));
            $cable->forceFill(['from_element_id' => $a->id, 'to_element_id' => $b->id, 'parent_id' => $cable->parent_id ?: $a->id])->save();

            return $cable->fresh();
        });
    }

    /** Las fibras que pasan por el poste siguen al poste. */
    private function dragCables(User $by, FtthElement $pole, array $old): void
    {
        $cables = FtthElement::where('type', 'cable')->whereNotNull('poles')->get()
            ->filter(fn (FtthElement $c) => in_array($pole->id, (array) $c->poles, false));
        foreach ($cables as $c) {
            $geo = $c->geometry;
            $changed = false;
            foreach ($geo as $k => $p) {
                if (abs((float) $p[0] - (float) $old[0]) < 5e-7 && abs((float) $p[1] - (float) $old[1]) < 5e-7) {
                    $geo[$k] = [(float) $pole->latitude, (float) $pole->longitude];
                    $changed = true;
                }
            }
            if ($changed) {
                $data = $this->baseData($c);
                $data['geometry'] = json_encode($geo);
                $this->ftth->saveElement($by, $data, $c);
            }
        }
    }

    /** Caja, ODF, central o cliente más cercano (≤ END_M) al inicio y al final de la ruta. @return array{0: ?FtthElement, 1: ?FtthElement} */
    public function ends(array $geometry): array
    {
        $first = $geometry[0];
        $last = $geometry[count($geometry) - 1];
        $find = function (array $p): ?FtthElement {
            $pad = 0.0004;
            $items = FtthElement::whereIn('type', array_merge(FtthElement::SPLICE_POINTS, ['cliente', 'registro', 'reserva']))
                ->where('geometry_type', 'Point')->where('status', '<>', 'retired')
                ->whereBetween('latitude', [$p[0] - $pad, $p[0] + $pad])->whereBetween('longitude', [$p[1] - $pad, $p[1] + $pad])
                ->get(['id', 'type', 'latitude', 'longitude']);

            return $this->nearest($items, (float) $p[0], (float) $p[1], self::END_M);
        };

        return [$find($first), $find($last)];
    }

    /* ------------------------------------------------------------------ hilos */

    /**
     * 2.40 · Al cambiar las troncales en los ajustes: los tramos de cada troncal toman sus hilos. No se puede
     * quitar una troncal que tiene tramos ni dejar fuera hilos en uso, reservados o con destino.
     *
     * @param  list<array{no: int, name: string, strands: int}>  $feeders
     */
    public function applyFeeders(User $by, array $feeders): void
    {
        $byNo = collect($feeders)->keyBy('no');
        $cables = FtthElement::where('type', 'cable')->where('network_level', 'feeder')->whereNotNull('feeder_no')->get();

        foreach ($cables->groupBy('feeder_no') as $no => $group) {
            if (! $byNo->has((int) $no)) {
                throw new AccessControlException("La troncal {$no} tiene ".$group->count().' tramo(s): reasígnelos antes de reducir la cantidad de troncales.');
            }

            $strands = (int) $byNo[(int) $no]['strands'];
            $busy = FtthStrand::whereIn('cable_id', $group->pluck('id'))->where('number', '>', $strands)
                ->where(fn ($q) => $q->where('status', '!=', 'free')->orWhereNotNull('destination'))->min('number');

            if ($busy) {
                throw new AccessControlException("La troncal {$no} usa el hilo {$busy}: no puede quedar con {$strands} hilos.");
            }
        }

        DB::transaction(function () use ($cables, $byNo) {
            foreach ($cables as $cable) {
                $strands = (int) $byNo[(int) $cable->feeder_no]['strands'];

                if ((int) $cable->fiber_count !== $strands) {
                    $cable->fiber_count = $strands;
                    $cable->save();
                }

                $this->ensureStrands($cable);
            }
        });
    }

    /** Crea los hilos que falten según los hilos del cable; quita los sobrantes que estén libres y sin destino. */
    public function ensureStrands(FtthElement $cable): void
    {
        $count = (int) $cable->fiber_count;
        if (! $cable->isCable() || $count < 1) {
            return;
        }
        $per = FtthElement::fibersPerTube($count);
        $have = $cable->strands()->pluck('number')->flip();
        $rows = [];
        for ($n = 1; $n <= $count; $n++) {
            if (! isset($have[$n])) {
                $rows[] = ['cable_id' => $cable->id, 'number' => $n, 'tube' => intdiv($n - 1, $per) + 1, 'status' => 'free',
                    'created_at' => now(), 'updated_at' => now()];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            FtthStrand::insert($chunk);
        }
        FtthStrand::where('cable_id', $cable->id)->where('number', '>', $count)->where('status', 'free')->whereNull('destination')->delete();
    }

    public function updateStrand(User $by, FtthStrand $strand, array $data): void
    {
        $before = $strand->only(['status', 'destination', 'notes']);
        $strand->fill([
            'status' => array_key_exists($data['status'] ?? '', FtthStrand::STATUSES) ? $data['status'] : $strand->status,
            'destination' => self::clean($data['destination'] ?? null, 190),
            'notes' => self::clean($data['notes'] ?? null, 255),
            'updated_by' => $by->id,
        ])->save();
        $this->audit->record('ftth.strand_updated', $by, $strand, $before, $strand->only(['status', 'destination', 'notes']));
    }

    /* ------------------------------------------------------------------ empalmes */

    public function addSplice(User $by, FtthElement $at, array $data): FtthSplice
    {
        if (! $at->isSplicePoint()) {
            throw new AccessControlException('Los empalmes se registran en una central, ODF, OLT, mufa, caja de distribución, splitter o NAP.');
        }
        $kind = array_key_exists($data['kind'] ?? '', FtthSplice::KINDS) ? $data['kind'] : 'fusion';
        $side = function (string $c, string $s) use ($data): array {
            $cable = ! empty($data[$c]) ? FtthElement::where('type', 'cable')->find((int) $data[$c]) : null;
            $strand = isset($data[$s]) && $data[$s] !== '' ? (int) $data[$s] : null;
            if (! empty($data[$c]) && ! $cable) {
                throw new AccessControlException('El cable elegido no existe.');
            }
            if ($cable && $strand !== null && ($strand < 1 || $strand > (int) $cable->fiber_count)) {
                throw new AccessControlException("El cable {$cable->label()} no tiene el hilo {$strand}.");
            }

            return [$cable, $strand];
        };
        [$in, $inN] = $side('in_cable_id', 'in_strand');
        [$out, $outN] = $side('out_cable_id', 'out_strand');
        if (! $in && ! $out) {
            throw new AccessControlException('Indique al menos un cable del empalme.');
        }
        if ($in && $out && $in->id === $out->id && $inN === $outN) {
            throw new AccessControlException('Un hilo no se empalma consigo mismo.');
        }
        $loss = isset($data['loss_db']) && $data['loss_db'] !== '' ? round((float) $data['loss_db'], 2) : null;
        if ($loss !== null && ($loss < 0 || $loss > 30)) {
            throw new AccessControlException('La pérdida debe estar entre 0 y 30 dB.');
        }

        return DB::transaction(function () use ($by, $at, $kind, $in, $inN, $out, $outN, $loss, $data) {
            $splice = FtthSplice::create([
                'ftth_element_id' => $at->id, 'kind' => $kind, 'in_cable_id' => $in?->id, 'in_strand' => $inN,
                'out_cable_id' => $out?->id, 'out_strand' => $outN, 'tray' => ! empty($data['tray']) ? (int) $data['tray'] : null,
                'loss_db' => $loss, 'notes' => self::clean($data['notes'] ?? null, 255), 'created_by' => $by->id,
            ]);
            foreach ([[$in, $inN, $out, $outN], [$out, $outN, $in, $inN]] as [$cable, $n, $other, $otherN]) {
                if ($cable && $n) {
                    $this->ensureStrands($cable);
                    FtthStrand::where('cable_id', $cable->id)->where('number', $n)->update([
                        'status' => 'used', 'updated_by' => $by->id, 'updated_at' => now(),
                        'destination' => mb_substr('Empalme en '.$at->label().($other ? ' → '.$other->label().($otherN ? ' h'.$otherN : '') : ''), 0, 190),
                    ]);
                }
            }
            if ($at->splice_capacity !== null || $at->type === 'mufa') {
                $at->forceFill(['splices_used' => $at->splices()->count()])->save();
            }
            $this->audit->record('ftth.splice_added', $by, $splice, null, $splice->only(['ftth_element_id', 'kind', 'in_cable_id', 'in_strand', 'out_cable_id', 'out_strand', 'loss_db']));

            return $splice;
        });
    }

    /**
     * 2.41 · Derivar hilos en una caja de empalme: se indica cuántos hilos siguen por el cable que sale; el sistema toma
     * los primeros libres del cable que entra (azul, naranja, verde…) o los que se elijan a mano, y los empalma con los
     * primeros libres del cable que sale, en orden.
     *
     * @param  list<int>|null  $strands  hilos del cable que entra elegidos a mano (null = automático)
     * @return list<array{0: int, 1: int}> pares [hilo que entra, hilo que sale]
     */
    public function deriveStrands(User $by, FtthElement $at, int $inId, int $outId, int $quantity, ?array $strands = null, ?string $kind = null): array
    {
        $in = FtthElement::where('type', 'cable')->find($inId);
        $out = FtthElement::where('type', 'cable')->find($outId);
        if (! $in || ! $out) {
            throw new AccessControlException('Elija el cable que entra y el que sale.');
        }
        if ($in->id === $out->id) {
            throw new AccessControlException('El cable que sale debe ser otro.');
        }
        $this->ensureStrands($in);
        $this->ensureStrands($out);
        $freeIn = $this->freeStrands($in);
        $freeOut = $this->freeStrands($out);

        if ($strands !== null && $strands !== []) {
            $strands = array_values(array_unique(array_map('intval', $strands)));
            sort($strands);
            $busy = array_diff($strands, $freeIn);
            if ($busy) {
                throw new AccessControlException('El hilo '.implode(', ', $busy).' de '.$in->label().' no está libre.');
            }
            $quantity = count($strands);
        } else {
            if ($quantity < 1) {
                throw new AccessControlException('Indique cuántos hilos siguen.');
            }
            if ($quantity > count($freeIn)) {
                throw new AccessControlException($in->label().' solo tiene '.count($freeIn).' hilo(s) libre(s).');
            }
            $strands = array_slice($freeIn, 0, $quantity);
        }
        if ($quantity > count($freeOut)) {
            throw new AccessControlException($out->label().' solo tiene '.count($freeOut).' hilo(s) libre(s): '.$quantity.' no caben.');
        }

        $pairs = [];
        DB::transaction(function () use ($by, $at, $in, $out, $strands, $freeOut, $kind, &$pairs) {
            foreach ($strands as $i => $n) {
                $this->addSplice($by, $at, ['kind' => $kind ?: 'fusion', 'in_cable_id' => $in->id, 'in_strand' => $n,
                    'out_cable_id' => $out->id, 'out_strand' => $freeOut[$i]]);
                $pairs[] = [$n, $freeOut[$i]];
            }
        });

        return $pairs;
    }

    /** Números de los hilos libres de un cable (sin empalme, reserva ni destino), en orden. */
    public function freeStrands(FtthElement $cable): array
    {
        $taken = FtthSplice::where(fn ($q) => $q->where('in_cable_id', $cable->id)->orWhere('out_cable_id', $cable->id))->get()
            ->flatMap(fn (FtthSplice $s) => array_filter([$s->in_cable_id === $cable->id ? $s->in_strand : null, $s->out_cable_id === $cable->id ? $s->out_strand : null]))
            ->map(fn ($n) => (int) $n)->all();

        return FtthStrand::where('cable_id', $cable->id)->where('status', 'free')->whereNull('destination')->orderBy('number')->pluck('number')
            ->map(fn ($n) => (int) $n)->reject(fn ($n) => in_array($n, $taken, true))->values()->all();
    }

    public function deleteSplice(User $by, FtthSplice $splice): void
    {
        DB::transaction(function () use ($by, $splice) {
            $at = $splice->element;
            $this->audit->record('ftth.splice_deleted', $by, $splice, $splice->only(['ftth_element_id', 'kind', 'in_cable_id', 'in_strand', 'out_cable_id', 'out_strand']), null);
            foreach ([[$splice->in_cable_id, $splice->in_strand], [$splice->out_cable_id, $splice->out_strand]] as [$cable, $n]) {
                if ($cable && $n && ! FtthSplice::whereKeyNot($splice->id)->where(fn ($q) => $q->where(fn ($q) => $q->where('in_cable_id', $cable)->where('in_strand', $n))
                    ->orWhere(fn ($q) => $q->where('out_cable_id', $cable)->where('out_strand', $n)))->exists()) {
                    FtthStrand::where('cable_id', $cable)->where('number', $n)->where('destination', 'like', 'Empalme en %')
                        ->update(['status' => 'free', 'destination' => null, 'updated_by' => $by->id, 'updated_at' => now()]);
                }
            }
            $splice->delete();
            if ($at && ($at->splice_capacity !== null || $at->type === 'mufa')) {
                $at->forceFill(['splices_used' => $at->splices()->count()])->save();
            }
        });
    }

    /* ------------------------------------------------------------------ fotos */

    public function addPhoto(User $by, FtthElement $element, UploadedFile $file, ?string $caption, ?float $lat = null, ?float $lng = null): FtthPhoto
    {
        $path = $file->store('ftth/'.$element->id, 'local');
        $photo = FtthPhoto::create(['ftth_element_id' => $element->id, 'path' => $path, 'caption' => self::clean($caption, 190),
            'latitude' => $lat, 'longitude' => $lng, 'user_id' => $by->id]);
        $this->audit->record('ftth.photo_added', $by, $photo, null, ['element' => $element->id, 'caption' => $photo->caption]);

        return $photo;
    }

    public function deletePhoto(User $by, FtthPhoto $photo): void
    {
        $this->audit->record('ftth.photo_deleted', $by, $photo, ['element' => $photo->ftth_element_id, 'caption' => $photo->caption], null);
        Storage::disk('local')->delete($photo->path);
        $photo->delete();
    }

    /* ------------------------------------------------------------------ despliegues */

    public function saveProject(User $by, array $data, ?FtthProject $project = null): FtthProject
    {
        $code = isset($data['code']) && trim((string) $data['code']) !== '' ? mb_strtoupper(trim((string) $data['code'])) : null;
        if ($code && FtthProject::where('code', $code)->when($project, fn ($q) => $q->whereKeyNot($project->id))->exists()) {
            throw new AccessControlException("Ya existe un despliegue con el código {$code}.");
        }
        $before = $project?->only(['code', 'name', 'zone', 'status', 'started_on', 'finished_on']);
        $project ??= new FtthProject(['created_by' => $by->id]);
        $project->fill([
            'code' => $code, 'name' => trim((string) $data['name']), 'zone' => self::clean($data['zone'] ?? null, 190),
            'status' => array_key_exists($data['status'] ?? '', FtthProject::STATUSES) ? $data['status'] : 'building',
            'started_on' => $data['started_on'] ?? null, 'finished_on' => $data['finished_on'] ?? null,
            'notes' => self::clean($data['notes'] ?? null, 5000), 'updated_by' => $by->id,
        ])->save();
        $this->audit->record($before ? 'ftth.project_updated' : 'ftth.project_created', $by, $project, $before,
            $project->only(['code', 'name', 'zone', 'status', 'started_on', 'finished_on']));

        return $project;
    }

    /** Elementos de un despliegue (o de toda la red si es null). */
    public function elements(?FtthProject $project): Collection
    {
        return FtthElement::query()->when($project, fn ($q) => $q->where('ftth_project_id', $project->id))
            ->withCount(['ports as used_ports_count' => fn ($q) => $q->where('status', 'active'), 'splices', 'photos'])
            ->orderBy('type')->orderBy('code')->orderBy('id')->get();
    }

    /** Resumen para la documentación: conteos, metros y kilómetros de fibra, puertos, hilos y empalmes. */
    public function summary(Collection $elements): array
    {
        $cables = $elements->where('type', 'cable');
        $ids = $cables->pluck('id');
        $strands = $ids->isEmpty() ? collect() : FtthStrand::whereIn('cable_id', $ids)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $withPorts = $elements->filter(fn ($e) => $e->total_ports);
        $splices = FtthSplice::whereIn('ftth_element_id', $elements->pluck('id'))->get(['kind', 'loss_db']);

        return [
            'by_type' => $elements->groupBy('type')->map->count()->sortKeys()->all(),
            'cable_m' => (int) $cables->sum(fn ($c) => $c->cableMeters()),
            'route_m' => (int) $cables->sum('length_m'),
            'slack_m' => (int) $cables->sum('slack_m'),
            'fiber_km' => round($cables->sum(fn ($c) => $c->fiberKm()), 2),
            'strands' => ['total' => (int) $strands->sum(), 'used' => (int) ($strands['used'] ?? 0), 'free' => (int) ($strands['free'] ?? 0),
                'reserved' => (int) ($strands['reserved'] ?? 0), 'damaged' => (int) ($strands['damaged'] ?? 0)],
            'ports' => ['total' => (int) $withPorts->sum('total_ports'), 'used' => (int) $withPorts->sum(fn ($e) => $e->usedPorts()),
                'free' => (int) $withPorts->sum(fn ($e) => $e->freePorts())],
            'splices' => $splices->count(),
            'avg_loss' => $splices->whereNotNull('loss_db')->avg('loss_db'),
            'poles' => (int) $elements->where('type', 'poste')->count(),
            'photos' => (int) $elements->sum('photos_count'),
        ];
    }

    /** Lista de materiales: cajas y equipos por marca/modelo, cable por tipo y hilos (metros), postes, empalmes. */
    public function materials(Collection $elements): array
    {
        $rows = [];
        foreach ($elements->where('type', '<>', 'cable')->whereNotIn('type', ['cobertura']) as $e) {
            $key = $e->typeLabel().'|'.trim(($e->brand ?? '').' '.($e->model ?? '')).'|'.($e->total_ports ? $e->total_ports.' puertos' : '').($e->splitter ? ' '.$e->splitter : '');
            $rows[$key] = ($rows[$key] ?? 0) + 1;
        }
        $items = collect($rows)->map(function ($qty, $key) {
            [$type, $model, $detail] = explode('|', $key);

            return ['item' => $type, 'model' => $model ?: '—', 'detail' => trim($detail) ?: '—', 'qty' => $qty, 'unit' => 'u'];
        })->values()->all();
        foreach ($elements->where('type', 'cable')->groupBy(fn ($c) => ($c->cable_type ?? '').'|'.((int) $c->fiber_count)) as $key => $group) {
            [$ct, $fc] = explode('|', $key);
            $items[] = ['item' => 'Cable de fibra '.(FtthElement::CABLE_TYPES[$ct] ?? 'sin tipo'), 'model' => trim(($group->first()->brand ?? '').' '.($group->first()->model ?? '')) ?: '—',
                'detail' => ($fc ?: '?').' hilos · '.$group->count().' tramo(s)', 'qty' => (int) $group->sum(fn ($c) => $c->cableMeters()), 'unit' => 'm'];
        }
        $splices = FtthSplice::whereIn('ftth_element_id', $elements->pluck('id'))->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');
        foreach ($splices as $kind => $n) {
            $items[] = ['item' => 'Empalme '.mb_strtolower(FtthSplice::KINDS[$kind] ?? $kind), 'model' => '—', 'detail' => '—', 'qty' => (int) $n, 'unit' => 'u'];
        }

        return $items;
    }

    /**
     * Diagrama de la red (SVG): de la central hacia el cliente, por columnas; cada fibra es una línea con su código,
     * hilos y metros; «se alimenta de» se dibuja punteado.
     */
    public function diagram(Collection $elements): string
    {
        $rank = ['central' => 0, 'olt' => 1, 'odf' => 2, 'mufa' => 3, 'distribucion' => 3, 'registro' => 3, 'reserva' => 3, 'splitter' => 4, 'nap' => 5, 'cliente' => 6, 'otro' => 3];
        $nodes = $elements->filter(fn ($e) => isset($rank[$e->type]) && $e->geometry_type === 'Point')->values();
        $cables = $elements->where('type', 'cable');
        if ($nodes->isEmpty()) {
            return '';
        }
        $cols = $nodes->groupBy(fn ($e) => $rank[$e->type])->sortKeys();
        $colW = 190;
        $rowH = 70;
        $pos = [];
        $maxRows = 1;
        $ci = 0;
        foreach ($cols as $r => $items) {
            foreach ($items->values() as $i => $e) {
                $pos[$e->id] = [30 + $ci * $colW, 40 + $i * $rowH];
            }
            $maxRows = max($maxRows, $items->count());
            $ci++;
        }
        $w = 60 + $ci * $colW;
        $h = 60 + $maxRows * $rowH;
        $esc = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$w.' '.$h.'" width="'.$w.'" height="'.$h.'" font-family="Inter, Arial, sans-serif" font-size="11">';
        $svg .= '<style>.lbl{fill:#1d2433}.sub{fill:#6b7280;font-size:10px}.cab{fill:#c62828;font-size:10px}</style>';
        foreach ($nodes as $e) {
            if ($e->parent_id && isset($pos[$e->parent_id]) && ! $cables->contains(fn ($c) => ($c->from_element_id === $e->parent_id && $c->to_element_id === $e->id)
                || ($c->to_element_id === $e->parent_id && $c->from_element_id === $e->id))) {
                [$x1, $y1] = $pos[$e->parent_id];
                [$x2, $y2] = $pos[$e->id];
                $svg .= '<line x1="'.($x1 + 150).'" y1="'.($y1 + 18).'" x2="'.$x2.'" y2="'.($y2 + 18).'" stroke="#90a4ae" stroke-dasharray="4 3"/>';
            }
        }
        foreach ($cables as $c) {
            if (! $c->from_element_id || ! $c->to_element_id || ! isset($pos[$c->from_element_id], $pos[$c->to_element_id])) {
                continue;
            }
            [$x1, $y1] = $pos[$c->from_element_id];
            [$x2, $y2] = $pos[$c->to_element_id];
            if ($x1 > $x2) {
                [$x1, $y1, $x2, $y2] = [$x2, $y2, $x1, $y1];
            }
            $sx = $x1 + 150;
            $sy = $y1 + 18;
            $ex = $x2;
            $ey = $y2 + 18;
            $svg .= '<path d="M'.$sx.' '.$sy.' C'.($sx + 25).' '.$sy.' '.($ex - 25).' '.$ey.' '.$ex.' '.$ey.'" fill="none" stroke="'.$esc($c->displayColor()).'" stroke-width="'.(1.5 + min(4, (int) $c->fiber_count / 24)).'"/>';
            $svg .= '<text class="cab" x="'.(($sx + $ex) / 2).'" y="'.((($sy + $ey) / 2) - 4).'" text-anchor="middle">'.$esc(($c->code ?: 'Fibra').' · '.($c->fiber_count ?: '?').'h · '.$c->cableMeters().' m').'</text>';
        }
        foreach ($nodes as $e) {
            [$x, $y] = $pos[$e->id];
            $color = $esc($e->displayColor());
            $sub = $e->typeLabel().($e->total_ports ? ' · '.$e->usedPorts().'/'.$e->total_ports.' pto' : '').($e->splitter ? ' · '.$e->splitter : '');
            $svg .= '<g><rect x="'.$x.'" y="'.$y.'" width="150" height="36" rx="7" fill="#fff" stroke="'.$color.'" stroke-width="2"/>';
            $svg .= '<rect x="'.$x.'" y="'.$y.'" width="6" height="36" rx="3" fill="'.$color.'"/>';
            $svg .= '<text class="lbl" x="'.($x + 12).'" y="'.($y + 15).'" font-weight="600">'.$esc(mb_strimwidth($e->label(), 0, 24, '…')).'</text>';
            $svg .= '<text class="sub" x="'.($x + 12).'" y="'.($y + 29).'">'.$esc(mb_strimwidth($sub, 0, 28, '…')).'</text></g>';
        }

        return $svg.'</svg>';
    }

    private static function clean(mixed $v, int $max): ?string
    {
        $v = is_string($v) ? trim($v) : null;

        return $v === null || $v === '' ? null : mb_substr($v, 0, $max);
    }
}
