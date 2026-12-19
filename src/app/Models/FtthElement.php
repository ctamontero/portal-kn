<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Elemento de la red FTTH. Geometría en [lat, lng]:
 * Point → [lat, lng] · LineString → [[lat, lng], …] · Polygon → [[[lat, lng], …], …] (anillos).
 */
class FtthElement extends Model
{
    public const TYPES = [
        'central' => 'Central / nodo', 'rack' => 'Rack', 'olt' => 'OLT', 'equipo' => 'Servidor / equipo core', 'odf' => 'ODF (distribuidor de fibra)',
        'nap' => 'Caja NAP', 'distribucion' => 'Caja de distribución', 'mufa' => 'Mufa / caja de empalme', 'splitter' => 'Splitter',
        'poste' => 'Poste', 'reserva' => 'Reserva de cable (coca)', 'registro' => 'Registro / cámara', 'cliente' => 'Cliente (ONT)',
        'cable' => 'Ruta de fibra', 'cobertura' => 'Zona de cobertura', 'otro' => 'Otro',
    ];

    /** 2.25 · Tipos «de unidad» (un punto en el mapa): se marcan con GPS o con un clic. */
    public const UNIT_TYPES = ['central', 'rack', 'olt', 'equipo', 'odf', 'mufa', 'distribucion', 'nap', 'splitter', 'poste', 'reserva', 'registro', 'cliente', 'otro'];

    /** 2.25 · Donde se hacen empalmes y se reparten hilos. */
    public const SPLICE_POINTS = ['central', 'odf', 'olt', 'mufa', 'distribucion', 'nap', 'splitter'];

    /** 2.25 · Hilos habituales por cable. */
    public const FIBER_COUNTS = [1, 2, 4, 6, 8, 12, 24, 36, 48, 72, 96, 144, 288];

    /** 2.25 · Código de colores de fibras y tubos (TIA-598). */
    public const FIBER_COLORS = [
        1 => ['Azul', '#1565c0'], 2 => ['Naranja', '#ef6c00'], 3 => ['Verde', '#2e7d32'], 4 => ['Marrón', '#6d4c41'],
        5 => ['Gris', '#90a4ae'], 6 => ['Blanco', '#f5f5f5'], 7 => ['Rojo', '#c62828'], 8 => ['Negro', '#212121'],
        9 => ['Amarillo', '#fdd835'], 10 => ['Violeta', '#7b1fa2'], 11 => ['Rosa', '#f06292'], 12 => ['Aguamarina', '#26c6da'],
    ];

    /** 2.16 · Niveles de la planta externa según la guía técnica del INDOTEL. */
    public const LEVELS = ['feeder' => 'Alimentación / transporte', 'distribution' => 'Distribución / media milla', 'access' => 'Acceso / última milla'];

    public const CABLE_TYPES = ['adss' => 'ADSS (autosoportado)', 'figura8' => 'Figura 8 (con mensajero)', 'drop' => 'Drop (acometida)',
        'ducto' => 'Canalizado / ducto', 'directo' => 'Enterrado directo', 'interior' => 'Interior'];

    public const MOUNTINGS = ['poste' => 'En poste', 'pared' => 'En pared / fachada', 'subterraneo' => 'Subterráneo / registro', 'interior' => 'Interior / rack'];

    /** Datos técnicos (expediente) que se guardan tal cual. */
    public const TECH = ['network_level', 'feeder_no', 'strand_no', 'street', 'parent_id', 'brand', 'model', 'datasheet_url', 'cable_type', 'fiber_count', 'slack_m',
        'splice_capacity', 'splices_used', 'installed_at', 'mounting', 'ftth_project_id'];

    /** Geometría que corresponde a cada tipo (null = cualquiera). */
    public const GEOMETRY = ['cable' => 'LineString', 'cobertura' => 'Polygon', 'otro' => null];

    public const STATUSES = ['active' => 'En servicio', 'planned' => 'Proyectado', 'retired' => 'Retirado'];

    public const COLORS = [
        'central' => '#4a148c', 'rack' => '#37474f', 'olt' => '#6a1b9a', 'equipo' => '#0d47a1', 'odf' => '#283593', 'nap' => '#1e88e5', 'distribucion' => '#3949ab', 'mufa' => '#f4511e',
        'splitter' => '#00897b', 'poste' => '#757575', 'reserva' => '#ff8f00', 'registro' => '#455a64', 'cliente' => '#2e7d32',
        'cable' => '#e53935', 'cobertura' => '#43a047', 'otro' => '#5d4037',
    ];

    protected $fillable = ['ftth_layer_id', 'type', 'code', 'name', 'geometry_type', 'geometry', 'latitude', 'longitude',
        'min_lat', 'max_lat', 'min_lng', 'max_lng', 'color', 'status', 'total_ports', 'reserved_ports', 'splitter',
        'service_radius_m', 'length_m', 'address', 'notes', 'source_fingerprint', 'created_by', 'updated_by',
        'network_level', 'feeder_no', 'strand_no', 'street', 'parent_id', 'brand', 'model', 'datasheet_url', 'cable_type', 'fiber_count', 'slack_m',
        'splice_capacity', 'splices_used', 'installed_at', 'mounting',
        'ftth_project_id', 'poles', 'from_element_id', 'to_element_id', 'gps_accuracy_m', 'captured_with', 'checked_at', 'checked_by',
        'condition', 'condition_notes', 'power_dbm', 'power_level', 'power_at'];

    protected function casts(): array
    {
        return ['geometry' => 'array', 'latitude' => 'float', 'longitude' => 'float', 'total_ports' => 'integer',
            'reserved_ports' => 'integer', 'service_radius_m' => 'integer', 'length_m' => 'integer',
            'fiber_count' => 'integer', 'feeder_no' => 'integer', 'strand_no' => 'integer', 'slack_m' => 'integer', 'splice_capacity' => 'integer', 'splices_used' => 'integer', 'installed_at' => 'date', 'checked_at' => 'datetime', 'power_at' => 'datetime', 'power_dbm' => 'float',
            'poles' => 'array', 'gps_accuracy_m' => 'integer'];
    }

    /** 2.40 · Calle del elemento: la indicada, o la primera parte de la dirección (hasta la coma). */
    /** 2.41 · Tipos que llevan el color del hilo que los alimenta. */
    public const STRAND_TYPES = ['nap', 'splitter'];

    /** [nombre, hex] del hilo que alimenta esta NAP o splitter (null si no tiene). */
    public function strandColor(): ?array
    {
        return $this->strand_no ? self::fiberColor((int) $this->strand_no) : null;
    }

    public function streetName(): ?string
    {
        $s = trim((string) ($this->street ?: strtok((string) $this->address, ',')));

        return $s === '' ? null : mb_convert_case(preg_replace('/\s+/', ' ', $s), MB_CASE_TITLE);
    }

    public static function geometryFor(string $type): ?string
    {
        return array_key_exists($type, self::GEOMETRY) ? self::GEOMETRY[$type] : 'Point';
    }

    public function layer(): BelongsTo
    {
        return $this->belongsTo(FtthLayer::class, 'ftth_layer_id');
    }

    public function ports(): HasMany
    {
        return $this->hasMany(FtthPort::class)->orderBy('port');
    }

    public function activePorts(): HasMany
    {
        return $this->hasMany(FtthPort::class)->where('status', 'active')->orderBy('port');
    }

    public function label(): string
    {
        if ($this->code && $this->name && $this->name !== $this->code) {
            return $this->code.' · '.$this->name;
        }

        return $this->code ?: ($this->name ?: $this->typeLabel());
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function displayColor(): string
    {
        return $this->color ?: (self::COLORS[$this->type] ?? '#008dd4');
    }

    public function hasPorts(): bool
    {
        return $this->type === 'nap' || ($this->total_ports ?? 0) > 0;
    }

    /** Puertos ocupados (usa used_ports_count si se cargó con withCount). */
    public function usedPorts(): int
    {
        return (int) ($this->used_ports_count ?? $this->activePorts()->count());
    }

    public function freePorts(): int
    {
        return max(0, (int) $this->total_ports - (int) $this->reserved_ports - $this->usedPorts());
    }

    /** ok (libres) · few (≤ 2 libres) · full (llena) · none (sin puertos registrados). */
    public function portState(): string
    {
        if (! $this->total_ports) {
            return 'none';
        }
        $free = $this->freePorts();

        return $free === 0 ? 'full' : ($free <= 2 ? 'few' : 'ok');
    }

    public function serviceRadius(): int
    {
        return $this->service_radius_m ?: FtthSetting::current()->default_service_radius_m;
    }

    /** Distancia en metros (Haversine). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** ¿El punto cae dentro de esta zona (primer anillo, menos los huecos)? */
    public function contains(float $lat, float $lng): bool
    {
        if ($this->geometry_type !== 'Polygon' || ! is_array($this->geometry) || ! $this->geometry) {
            return false;
        }
        if ($this->min_lat !== null && ($lat < (float) $this->min_lat || $lat > (float) $this->max_lat || $lng < (float) $this->min_lng || $lng > (float) $this->max_lng)) {
            return false;
        }
        $rings = array_values($this->geometry);
        if (! self::inRing($lat, $lng, $rings[0])) {
            return false;
        }
        foreach (array_slice($rings, 1) as $hole) {
            if (self::inRing($lat, $lng, $hole)) {
                return false;
            }
        }

        return true;
    }

    private static function inRing(float $lat, float $lng, mixed $ring): bool
    {
        if (! is_array($ring) || count($ring) < 3) {
            return false;
        }
        $inside = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$yi, $xi] = [(float) $ring[$i][0], (float) $ring[$i][1]];
            [$yj, $xj] = [(float) $ring[$j][0], (float) $ring[$j][1]];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** Puntos [lat, lng] de la geometría (para centro, límites y largo). */
    public static function points(string $geometryType, array $geometry): array
    {
        return match ($geometryType) {
            'Point' => [$geometry],
            'LineString' => $geometry,
            'Polygon' => $geometry[0] ?? [],
            default => [],
        };
    }

    /**
     * Centro, límites y largo calculados de la geometría.
     *
     * @return array<string, float|int|null>
     */
    public static function derived(string $geometryType, array $geometry): array
    {
        $pts = self::points($geometryType, $geometry);
        $lats = array_map(fn ($p) => (float) $p[0], $pts);
        $lngs = array_map(fn ($p) => (float) $p[1], $pts);
        $length = null;
        if ($geometryType === 'LineString') {
            $length = 0.0;
            for ($i = 1; $i < count($pts); $i++) {
                $length += self::distance((float) $pts[$i - 1][0], (float) $pts[$i - 1][1], (float) $pts[$i][0], (float) $pts[$i][1]);
            }
            $length = (int) round($length);
        }
        $center = $geometryType === 'Point' ? [$lats[0], $lngs[0]]
            : ($geometryType === 'LineString' ? [(float) $pts[intdiv(count($pts), 2)][0], (float) $pts[intdiv(count($pts), 2)][1]]
                : [(min($lats) + max($lats)) / 2, (min($lngs) + max($lngs)) / 2]);

        return ['latitude' => round($center[0], 7), 'longitude' => round($center[1], 7),
            'min_lat' => min($lats), 'max_lat' => max($lats), 'min_lng' => min($lngs), 'max_lng' => max($lngs), 'length_m' => $length];
    }

    /**
     * Valida y normaliza una geometría (coordenadas válidas, redondeadas a 7 decimales).
     *
     * @throws \InvalidArgumentException
     */
    public static function normalize(string $geometryType, mixed $geometry): array
    {
        $point = function (mixed $p): array {
            if (! is_array($p) || count($p) < 2 || ! is_numeric($p[0]) || ! is_numeric($p[1])) {
                throw new \InvalidArgumentException('Coordenada no válida.');
            }
            $lat = (float) $p[0];
            $lng = (float) $p[1];
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                throw new \InvalidArgumentException('Coordenada fuera de rango.');
            }

            return [round($lat, 7), round($lng, 7)];
        };
        $list = fn (mixed $l, int $min) => is_array($l) && count($l) >= $min
            ? array_map($point, array_values($l))
            : throw new \InvalidArgumentException('La línea o zona necesita al menos '.$min.' puntos.');

        return match ($geometryType) {
            'Point' => $point($geometry),
            'LineString' => $list($geometry, 2),
            'Polygon' => is_array($geometry) && $geometry ? array_map(fn ($ring) => $list($ring, 3), array_values($geometry))
                : throw new \InvalidArgumentException('La zona necesita al menos 3 puntos.'),
            default => throw new \InvalidArgumentException('Tipo de geometría no válido.'),
        };
    }

    /* ---------------- 2.16 · datos técnicos ---------------- */

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** Metros de cable del tramo: recorrido medido en el mapa + reserva (cocas). */
    public function cableMeters(): int
    {
        return $this->geometry_type === 'LineString' ? (int) $this->length_m + (int) $this->slack_m : 0;
    }

    /** Kilómetros de fibra (metros de cable × hilos). */
    public function fiberKm(): float
    {
        return round($this->cableMeters() * max(1, (int) $this->fiber_count) / 1000, 3);
    }

    /* ---------------- 2.25 · documentación de la red ---------------- */

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(FtthProject::class, 'ftth_project_id');
    }

    public function strands(): HasMany
    {
        return $this->hasMany(FtthStrand::class, 'cable_id')->orderBy('number');
    }

    public function splices(): HasMany
    {
        return $this->hasMany(FtthSplice::class)->orderBy('tray')->orderBy('id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(FtthPhoto::class)->latest('id');
    }

    public function fromElement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'from_element_id');
    }

    public function toElement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'to_element_id');
    }

    public function isCable(): bool
    {
        return $this->type === 'cable';
    }

    public function isSplicePoint(): bool
    {
        return in_array($this->type, self::SPLICE_POINTS, true);
    }

    /** Hilos por tubo (12, o todos en un tubo si son menos). */
    public static function fibersPerTube(int $count): int
    {
        return max(1, min(12, $count));
    }

    /** [nombre, hex] del color de un hilo o tubo (1..12, y se repite). */
    public static function fiberColor(int $n): array
    {
        return self::FIBER_COLORS[(($n - 1) % 12) + 1];
    }

    public function levelLabel(): ?string
    {
        return self::LEVELS[$this->network_level] ?? null;
    }
}
