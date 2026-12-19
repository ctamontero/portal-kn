<?php

namespace App\Domain\Ftth;

use App\Models\FtthElement;
use App\Models\FtthPort;
use App\Models\FtthProject;
use App\Models\FtthStrand;
use Illuminate\Support\Collection;

/**
 * 2.27 · Dashboard FTTH: inventario, jerarquía (Oficina → Rack → ODF → caja de empalme → caja de distribución → NAP → clientes),
 * capacidad y uso, zonas de cobertura. Todo se calcula de lo registrado; la jerarquía sale de:
 *  1) el «pertenece a» (parent_id) que se haya puesto;
 *  2) las fibras: cada fibra une los dos elementos de sus extremos (si no se guardaron, se buscan a menos de 25 m);
 *  3) la cercanía, para rack y equipos (al rack u oficina más cercanos).
 */
class FtthDashboard
{
    /** Orden en el esquema. Reserva y registro dejan pasar la fibra pero no se dibujan (null). */
    public const RANK = ['central' => 0, 'rack' => 1, 'olt' => 2, 'equipo' => 2, 'odf' => 3, 'mufa' => 4, 'splitter' => 5, 'distribucion' => 5,
        'nap' => 6, 'cliente' => 7];

    public const PREFIX = ['central' => 'OF', 'rack' => 'RK', 'olt' => 'EQ', 'equipo' => 'EQ', 'odf' => 'ODF', 'mufa' => 'CE', 'distribucion' => 'CD',
        'splitter' => 'SP', 'nap' => 'NAP', 'cliente' => 'CLI', 'poste' => 'P', 'reserva' => 'RS', 'registro' => 'RG', 'otro' => 'OT', 'cable' => 'FO'];

    private const TRANSPARENT = ['reserva', 'registro'];

    private const END_M = 25.0;

    /** @return array<string, mixed> */
    public function build(): array
    {
        $all = FtthElement::query()
            ->withCount(['ports as used_ports_count' => fn ($q) => $q->where('status', 'active'), 'photos'])
            ->with('project:id,code,name,zone')
            ->get();
        $points = $all->filter(fn (FtthElement $e) => $e->geometry_type === 'Point' && $e->latitude !== null)->keyBy('id');
        $cables = $all->where('type', 'cable')->values();
        $zones = $all->where('type', 'cobertura')->values();
        $grid = $this->grid($points->filter(fn ($e) => isset(self::RANK[$e->type]) || in_array($e->type, self::TRANSPARENT, true)));
        $poles = $this->grid($points->where('type', 'poste'));

        // fibras: extremos y vecinos
        $adj = [];
        $cableEnds = [];
        foreach ($cables as $c) {
            $from = $c->from_element_id;
            $to = $c->to_element_id;
            $geo = is_array($c->geometry) ? array_values($c->geometry) : [];
            if ((! $from || ! $to) && count($geo) >= 2) {
                $from = $from ?: $this->nearest($grid, $geo[0], self::END_M)?->id;
                $to = $to ?: $this->nearest($grid, $geo[count($geo) - 1], self::END_M)?->id;
            }
            $cableEnds[$c->id] = [$from, $to];
            if ($from && $to && $from !== $to && $points->has($from) && $points->has($to)) {
                $adj[$from][] = [$to, $c->id];
                $adj[$to][] = [$from, $c->id];
            }
        }

        $parent = $this->hierarchy($points, $adj);

        // hilos por fibra (para ODF y cajas de empalme)
        $strands = $cables->isEmpty() ? collect() : FtthStrand::whereIn('cable_id', $cables->pluck('id'))
            ->selectRaw('cable_id, status, count(*) as n')->groupBy('cable_id', 'status')->get()->groupBy('cable_id');
        $cableById = $cables->keyBy('id');
        $touching = [];
        foreach ($cableEnds as $cid => [$f, $t]) {
            foreach ([$f, $t] as $id) {
                if ($id) {
                    $touching[$id][] = $cid;
                }
            }
        }

        $zoneOf = function (FtthElement $e) use ($zones): ?string {
            foreach ($zones as $z) {
                if ($e->latitude !== null && $z->contains((float) $e->latitude, (float) $e->longitude)) {
                    return $this->zoneName($z);
                }
            }

            return $e->project?->zone ?: null;
        };

        $items = [];
        foreach ($points as $e) {
            if (! isset(self::RANK[$e->type]) && ! in_array($e->type, ['otro'], true)) {
                continue;   // postes, reservas y registros quedan en el mapa, no en el inventario
            }
            $zone = $zoneOf($e);
            [$cap, $capN, $used, $unit] = $this->capacity($e, $touching[$e->id] ?? [], $cableById, $strands);
            $pole = $this->nearest($poles, [$e->latitude, $e->longitude], 15.0);
            $pa = $parent[$e->id] ?? null;
            $items[] = [
                'id' => (self::PREFIX[$e->type] ?? 'EL').'-'.str_pad((string) $e->id, 4, '0', STR_PAD_LEFT), 'eid' => $e->id, 'k' => 'e',
                't' => $e->type, 'code' => $e->code, 'name' => $e->name, 'label' => $e->label(), 'st' => $this->state($e->status, $capN, $used),
                'status' => $e->status, 'lat' => (float) $e->latitude, 'lng' => (float) $e->longitude, 'zone' => $zone,
                'loc' => $e->address ?: trim(($zone ?: '').($pole ? ($zone ? ' - ' : '').'Poste '.($pole->code ?: $pole->id) : '')) ?: null,
                'pa' => $pa, 'to' => $pa && $points->has($pa) ? $points[$pa]->label() : null,
                'cap' => $cap, 'capn' => $capN, 'used' => $used, 'unit' => $unit, 'hn' => $e->strand_no,
                'ports' => $e->total_ports ? 'P1 – P'.$e->total_ports : null,
                'free' => $this->freeStrands($touching[$e->id] ?? [], $cableById, $strands),
                'clients' => $e->type === 'nap' ? (int) $e->used_ports_count : null,
                'brand' => trim(($e->brand ?? '').' '.($e->model ?? '')) ?: null, 'splitter' => $e->splitter,
                'upd' => $e->updated_at?->format('d/m/Y H:i'), 'notes' => $e->notes, 'photos' => (int) $e->photos_count,
                'project' => $e->project?->code ?: $e->project?->name, 'cb' => $e->created_by,
            ];
        }

        // clientes conectados en los puertos de las NAP
        $napIds = $points->where('type', 'nap')->keys();
        $ports = $napIds->isEmpty() ? collect() : FtthPort::active()->whereIn('ftth_element_id', $napIds)->orderBy('ftth_element_id')->orderBy('port')->get();
        foreach ($ports as $p) {
            $nap = $points[$p->ftth_element_id];
            $items[] = [
                'id' => 'CLI-'.str_pad((string) $p->id, 4, '0', STR_PAD_LEFT), 'pid' => $p->id, 'k' => 'p', 't' => 'cliente',
                'code' => $p->nic, 'name' => $p->client_name ?: ($p->nic ? 'NIC '.$p->nic : 'Cliente'), 'label' => trim(($p->nic ? $p->nic.' - ' : '').($p->client_name ?? '')) ?: 'Cliente',
                'st' => 'uso', 'status' => 'active', 'lat' => (float) $nap->latitude, 'lng' => (float) $nap->longitude, 'zone' => $zoneOf($nap),
                'loc' => $nap->address ?: $zoneOf($nap), 'pa' => $nap->id, 'to' => ($nap->code ?: $nap->label()).' (P'.str_pad((string) $p->port, 2, '0', STR_PAD_LEFT).')',
                'cap' => '1 puerto', 'capn' => 1, 'used' => 1, 'unit' => 'puerto', 'ports' => 'P'.str_pad((string) $p->port, 2, '0', STR_PAD_LEFT),
                'free' => null, 'clients' => null, 'brand' => null, 'splitter' => null,
                'upd' => ($p->connected_at ?? $p->updated_at)?->format('d/m/Y H:i'), 'notes' => $p->notes, 'photos' => 0, 'project' => null, 'cb' => null,
            ];
        }

        $clientElements = $points->where('type', 'cliente')->count();
        $byType = $points->groupBy('type')->map->count();
        $center = $points->whereIn('type', ['central', 'odf', 'olt'])->first() ?? $points->first();

        return [
            'kpis' => [
                'central' => (int) ($byType['central'] ?? 0), 'rack' => (int) ($byType['rack'] ?? 0),
                'equipo' => (int) (($byType['equipo'] ?? 0) + ($byType['olt'] ?? 0)), 'odf' => (int) ($byType['odf'] ?? 0),
                'mufa' => (int) ($byType['mufa'] ?? 0), 'distribucion' => (int) (($byType['distribucion'] ?? 0) + ($byType['splitter'] ?? 0)),
                'nap' => (int) ($byType['nap'] ?? 0), 'clientes' => $ports->count() ?: $clientElements,
            ],
            'items' => $items,
            'zones' => $zones->map(function (FtthElement $z) use ($points) {
                $inside = $points->filter(fn ($e) => in_array($e->type, ['nap', 'cliente'], true) && $z->contains((float) $e->latitude, (float) $e->longitude));

                return ['id' => $z->id, 'name' => $this->zoneName($z), 'color' => $z->displayColor(), 'rings' => $z->geometry,
                    'clients' => (int) $inside->sum(fn ($e) => $e->type === 'nap' ? (int) $e->used_ports_count : 1)];
            })->values(),
            'cables' => $cables->map(fn (FtthElement $c) => ['id' => $c->id, 'code' => $c->code, 'fibers' => $c->fiber_count, 'lv' => $c->network_level, 'm' => $c->length_m,
                'a' => $cableEnds[$c->id][0], 'b' => $cableEnds[$c->id][1], 'c' => $c->geometry, 'status' => $c->status])->values(),
            'poles' => $points->where('type', 'poste')->count(),
            'center' => $center ? [(float) $center->latitude, (float) $center->longitude] : null,
        ];
    }

    /** Padre de cada elemento en el esquema (id → id). */
    private function hierarchy(Collection $points, array $adj): array
    {
        $rank = fn (int $id) => self::RANK[$points[$id]->type] ?? null;
        $parent = [];
        // 1) lo indicado a mano, si tiene sentido (el padre va antes en la jerarquía)
        foreach ($points as $e) {
            if ($e->parent_id && $points->has($e->parent_id) && isset(self::RANK[$e->type])) {
                $pr = $rank($e->parent_id);
                if ($pr !== null && $pr < self::RANK[$e->type]) {
                    $parent[$e->id] = $e->parent_id;
                }
            }
        }
        // 2) rack y equipos: al más cercano del nivel de arriba
        $centrals = $points->where('type', 'central')->values();
        $racks = $points->where('type', 'rack')->values();
        foreach ($points as $e) {
            if (isset($parent[$e->id])) {
                continue;
            }
            $up = match ($e->type) {
                'rack' => $centrals,
                'olt', 'equipo', 'odf' => $racks->isNotEmpty() ? $racks : $centrals,
                default => null,
            };
            if ($up && $up->isNotEmpty()) {
                $parent[$e->id] = $up->sortBy(fn ($u) => FtthElement::distance((float) $e->latitude, (float) $e->longitude, (float) $u->latitude, (float) $u->longitude))->first()->id;
            }
        }
        // 3) por las fibras, desde la oficina, el rack, los equipos y los ODF hacia afuera
        $queue = $points->filter(fn ($e) => isset(self::RANK[$e->type]) && self::RANK[$e->type] <= 3)
            ->sortBy(fn ($e) => self::RANK[$e->type] * 1e9 + $e->id)->keys()->all();
        $seen = array_fill_keys($queue, true);
        $eff = [];   // rango efectivo: reserva y registro heredan el de quien los alimenta
        foreach ($queue as $id) {
            $eff[$id] = $rank($id) ?? 0;
        }
        for ($i = 0; $i < count($queue); $i++) {
            $id = $queue[$i];
            foreach ($adj[$id] ?? [] as [$n]) {
                if (isset($seen[$n])) {
                    continue;
                }
                $nr = $rank($n);
                if ($nr !== null && $nr < $eff[$id]) {
                    continue;   // no se sube en la jerarquía (una NAP no alimenta una caja de empalme)
                }
                $seen[$n] = true;
                $eff[$n] = $nr ?? $eff[$id];
                if (! isset($parent[$n])) {
                    $parent[$n] = $id;
                }
                $queue[] = $n;
            }
        }
        // las reservas y registros no se dibujan: sus hijos cuelgan del de arriba
        $visible = [];
        foreach ($parent as $child => $p) {
            $guard = 0;
            while ($p && in_array($points[$p]->type ?? '', self::TRANSPARENT, true) && $guard++ < 50) {
                $p = $parent[$p] ?? null;
            }
            if ($p) {
                $visible[$child] = $p;
            }
        }

        return $visible;
    }

    /** @return array{0: ?string, 1: int, 2: int, 3: ?string} texto, capacidad, uso, unidad */
    private function capacity(FtthElement $e, array $cableIds, Collection $cables, Collection $strands): array
    {
        if ($e->type === 'cliente') {
            return ['1 puerto', 1, 1, 'puerto'];
        }
        if ($e->total_ports) {
            return [number_format((int) $e->total_ports).' puertos', (int) $e->total_ports, (int) $e->used_ports_count, 'puertos'];
        }
        if (in_array($e->type, ['odf', 'mufa', 'distribucion', 'splitter'], true) && $cableIds) {
            $fibers = (int) collect($cableIds)->map(fn ($id) => (int) ($cables[$id]->fiber_count ?? 0))->max();
            $used = (int) collect($cableIds)->sum(fn ($id) => (int) ($strands[$id] ?? collect())->where('status', 'used')->sum('n'));
            $fibers = max($fibers, (int) $e->splice_capacity);
            if ($fibers > 0) {
                return [$fibers.' hilos', $fibers, min($used, $fibers), 'hilos'];
            }
        }
        if ($e->splice_capacity) {
            return [$e->splice_capacity.' empalmes', (int) $e->splice_capacity, (int) $e->splices_used, 'empalmes'];
        }

        return [null, 0, 0, null];
    }

    private function freeStrands(array $cableIds, Collection $cables, Collection $strands): ?int
    {
        if (! $cableIds) {
            return null;
        }
        $free = 0;
        $known = false;
        foreach ($cableIds as $id) {
            $rows = $strands[$id] ?? collect();
            if ($rows->isNotEmpty()) {
                $known = true;
                $free += (int) $rows->where('status', 'free')->sum('n');
            } elseif ($cables[$id]->fiber_count ?? null) {
                $known = true;
                $free += (int) $cables[$id]->fiber_count;
            }
        }

        return $known ? $free : null;
    }

    /** activo · uso (≥ 80 %) · disponible (sin uso) · pendiente (proyectado) · retirado */
    private function state(?string $status, int $cap, int $used): string
    {
        if ($status === 'planned') {
            return 'pendiente';
        }
        if ($status === 'retired') {
            return 'retirado';
        }
        if ($cap > 0) {
            if ($used === 0) {
                return 'disponible';
            }
            if ($used * 100 >= $cap * 80) {
                return 'uso';
            }
        }

        return 'activo';
    }

    private function zoneName(FtthElement $z): string
    {
        return $z->name ?: ($z->code ?: 'Zona '.$z->id);
    }

    /* ------------------------------------------------------------------ búsqueda por cercanía (rejilla ~ 110 m) */

    private function grid(Collection $points): array
    {
        $g = [];
        foreach ($points as $p) {
            $g[(int) floor($p->latitude * 1000).':'.(int) floor($p->longitude * 1000)][] = $p;
        }

        return $g;
    }

    private function nearest(array $grid, array $pt, float $maxM): ?FtthElement
    {
        if (! isset($pt[0], $pt[1])) {
            return null;
        }
        $lat = (float) $pt[0];
        $lng = (float) $pt[1];
        $ci = (int) floor($lat * 1000);
        $cj = (int) floor($lng * 1000);
        $best = null;
        $bestD = $maxM;
        for ($i = $ci - 1; $i <= $ci + 1; $i++) {
            for ($j = $cj - 1; $j <= $cj + 1; $j++) {
                foreach ($grid[$i.':'.$j] ?? [] as $p) {
                    $d = FtthElement::distance($lat, $lng, (float) $p->latitude, (float) $p->longitude);
                    if ($d <= $bestD) {
                        $best = $p;
                        $bestD = $d;
                    }
                }
            }
        }

        return $best;
    }

    /** Despliegues para la sección Documentos. */
    public function projects(): Collection
    {
        return FtthProject::withCount('elements')->orderByRaw("case status when 'building' then 0 when 'planned' then 1 else 2 end")->orderBy('name')->get();
    }
}
