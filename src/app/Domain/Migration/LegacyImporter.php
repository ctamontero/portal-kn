<?php

namespace App\Domain\Migration;

use App\Domain\Audit\AuditLogger;
use App\Domain\Ftth\KmlImporter;
use App\Models\DailyClosing;
use App\Models\FtthElement;
use App\Models\FtthLayer;
use App\Models\FtthSetting;
use App\Models\FuelLoad;
use App\Models\LegacyImportRun;
use App\Models\LibraryDocument;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 2.11 · Fase 9: trae del portal anterior (copia en la base «legacy») lo que el portal nuevo aún no tiene:
 * la red FTTH, los vehículos (con su asignación y cargas de combustible) y la lista de documentos.
 * Todo es idempotente: volver a ejecutarlo no duplica nada. Usuarios y empleados ya se migraron en las Fases 1 y 2.
 */
class LegacyImporter
{
    public const MODULES = [
        'ftth' => ['Mapa FTTH', ['ftth_kn_elements', 'ftth_map_zones']],
        'vehicles' => ['Vehículos, asignaciones y combustible', ['vehicles']],
        'documents' => ['Biblioteca (lista de documentos)', ['kn_documents']],
        'closings' => ['Cierres diarios de caja (para consulta)', ['portal_daily_closings']],
    ];

    /** Cosas del portal anterior que no se migran aquí (y por qué). */
    public const NOT_MIGRATED = [
        'Nómina, volantes y préstamos' => 'Son del SICF-RD: descargue abajo el archivo de quincenas y cárguelo en el SICF (Nómina → Importar quincenas del portal anterior).',
        'Cierres de caja en el SICF' => 'Los cierres viejos se ven aquí, pero al SICF van por archivo (Tesorería → Cierres de caja). Desde el 1/12 el SICF los trae solo.',
        'Órdenes de trabajo del portal anterior' => 'Eran 2 de prueba; las órdenes nuevas vienen de DomISP.',
        'Archivos (PDF de documentos, recibos de combustible, evidencias)' => 'Están en el servidor de HostGator, fuera de la base de datos: los documentos se suben de nuevo en la Biblioteca.',
        'Sesiones, intentos de acceso y auditoría vieja' => 'Quedan en la copia de solo lectura del portal anterior.',
    ];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function available(): bool
    {
        if (! config('database.connections.legacy')) {
            return false;
        }
        try {
            return Schema::connection('legacy')->hasTable('users');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, array{label: string, legacy: ?int, imported: int, last: ?LegacyImportRun}> */
    public function status(): array
    {
        $out = [];
        foreach (self::MODULES as $key => [$label, $tables]) {
            $legacy = null;
            if ($this->available()) {
                $legacy = 0;
                foreach ($tables as $t) {
                    $legacy += Schema::connection('legacy')->hasTable($t) ? $this->db()->table($t)->count() : 0;
                }
            }
            $out[$key] = [
                'label' => $label, 'legacy' => $legacy,
                'imported' => match ($key) {
                    'ftth' => FtthElement::where('source_fingerprint', 'like', 'lg-%')->count(),
                    'vehicles' => Vehicle::whereNotNull('legacy_id')->count(),
                    'documents' => LibraryDocument::whereNotNull('legacy_id')->count(),
                    'closings' => DailyClosing::whereNotNull('legacy_id')->count(),
                },
                'last' => LegacyImportRun::with('user')->where('module', $key)->where('dry_run', false)->latest('id')->first(),
            ];
        }

        return $out;
    }

    /** @return array<string, int|string> */
    public function run(string $module, ?User $by = null, bool $dry = false): array
    {
        if (! $this->available()) {
            throw new \RuntimeException('No hay copia del portal anterior: impórtela con «sudo bash deploy/install.sh --import-legacy respaldo.sql.gz».');
        }
        if (! array_key_exists($module, self::MODULES)) {
            throw new \InvalidArgumentException('Módulo desconocido: '.$module);
        }
        // En «prueba» se hace todo y al final se deshace: muestra lo que haría sin cambiar nada
        DB::beginTransaction();
        try {
            $stats = match ($module) {
                'ftth' => $this->ftth($by),
                'vehicles' => $this->vehicles($by),
                'documents' => $this->documents($by),
                'closings' => $this->closings($by),
            };
            $dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        LegacyImportRun::create(['module' => $module, 'dry_run' => $dry, 'stats' => $stats, 'user_id' => $by?->id]);
        if (! $dry) {
            $this->audit->record('legacy.imported', $by, null, null, ['module' => $module] + $stats);
        }

        return $stats;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection('legacy');
    }

    /* ------------------------------ red FTTH ------------------------------ */

    /** @return array<string, int> */
    private function ftth(?User $by): array
    {
        $s = ['created' => 0, 'skipped' => 0, 'invalid' => 0, 'naps' => 0, 'layers' => 0];
        $layers = [];
        $layerFor = function (string $name, ?string $color) use (&$layers, &$s): FtthLayer {
            if (! isset($layers[$name])) {
                $layer = FtthLayer::firstOrCreate(['name' => mb_substr($name, 0, 160)], ['color' => $color ?: '#008dd4', 'visible' => true]);
                $s['layers'] += $layer->wasRecentlyCreated ? 1 : 0;
                $layers[$name] = $layer;
            }

            return $layers[$name];
        };

        if (Schema::connection('legacy')->hasTable('ftth_kn_elements')) {
            foreach ($this->db()->table('ftth_kn_elements')->where('status', '!=', 'deleted')->orderBy('id')->cursor() as $old) {
                $g = (string) $old->geometry_type;
                $raw = json_decode((string) $old->geometry_json, true);
                $geometry = match ($g) {
                    'Point' => is_array($raw) ? [$raw[0] ?? null, $raw[1] ?? null] : null,
                    'LineString' => is_array($raw) ? array_map(fn ($p) => [$p[0] ?? null, $p[1] ?? null], $raw) : null,
                    'Polygon' => is_array($raw) ? array_map(fn ($ring) => array_map(fn ($p) => [$p[0] ?? null, $p[1] ?? null], (array) $ring), $raw) : null,
                    default => null,
                };
                try {
                    $geometry = FtthElement::normalize($g, $geometry);
                } catch (\InvalidArgumentException) {
                    $s['invalid']++;

                    continue;
                }
                $fingerprint = 'lg-'.substr($old->source_fingerprint ?: hash('sha256', 'kn'.$old->id), 0, 61);
                if (FtthElement::where('source_fingerprint', $fingerprint)->exists()) {
                    $s['skipped']++;

                    continue;
                }
                $name = self::clean((string) $old->name);
                $parts = array_map('trim', explode(' / ', (string) $old->layer_name));
                $style = json_decode((string) $old->style_json, true) ?: [];
                $type = self::ftthType((string) $old->asset_type, $name, array_slice($parts, 1), (string) ($style['icon_href'] ?? ''), $g);
                $layerName = trim(preg_replace('/\.km[lz]$/i', '', $parts[0] ?? 'Portal anterior'));
                $lineColor = isset($style['line_color']) && preg_match('/^#[0-9a-f]{6}$/i', $style['line_color']) ? strtolower($style['line_color']) : null;
                $layer = $layerFor($layerName ?: 'Portal anterior', $g === 'LineString' ? $lineColor : null);
                $code = in_array($type, ['nap', 'mufa', 'olt', 'splitter'], true) && $name !== '' ? mb_strtoupper(mb_substr($name, 0, 80)) : null;
                if ($code && FtthElement::where('code', $code)->exists()) {
                    $code = null;
                }
                FtthElement::create([
                    'ftth_layer_id' => $layer->id, 'type' => $type, 'code' => $code, 'name' => $name ?: null, 'status' => 'active',
                    'geometry_type' => $g, 'geometry' => $geometry, 'color' => $g === 'Point' ? null : ($type === 'cobertura' ? null : $lineColor),
                    'notes' => $old->notes ?: null, 'source_fingerprint' => $fingerprint, 'created_by' => $by?->id, 'updated_by' => $by?->id,
                ] + FtthElement::derived($g, $geometry));
                $s['created']++;
                $s['naps'] += $type === 'nap' ? 1 : 0;
            }
        }

        if (Schema::connection('legacy')->hasTable('ftth_map_zones')) {
            $projects = Schema::connection('legacy')->hasTable('ftth_map_projects') ? $this->db()->table('ftth_map_projects')->pluck('name', 'id') : collect();
            foreach ($this->db()->table('ftth_map_zones')->orderBy('id')->get() as $zone) {
                $geo = json_decode((string) $zone->geometry_json, true);
                $coords = $geo['coordinates'] ?? null;
                try {
                    // GeoJSON viene en [longitud, latitud]
                    $geometry = FtthElement::normalize('Polygon', is_array($coords) ? array_map(fn ($ring) => array_map(fn ($p) => [$p[1] ?? null, $p[0] ?? null], (array) $ring), $coords) : null);
                } catch (\InvalidArgumentException) {
                    $s['invalid']++;

                    continue;
                }
                $fingerprint = 'lg-zone-'.$zone->id;
                if (FtthElement::where('source_fingerprint', $fingerprint)->exists()) {
                    $s['skipped']++;

                    continue;
                }
                $layer = $layerFor('Zonas · '.self::clean((string) ($projects[$zone->project_id] ?? 'Portal anterior')), null);
                $color = preg_match('/^#[0-9a-f]{6}$/i', (string) $zone->color) ? strtolower($zone->color) : null;
                FtthElement::create([
                    'ftth_layer_id' => $layer->id, 'type' => 'cobertura', 'name' => self::clean((string) $zone->name) ?: null,
                    'status' => $zone->status === 'active' ? 'active' : 'planned', 'geometry_type' => 'Polygon', 'geometry' => $geometry,
                    'color' => $color, 'notes' => $zone->notes ?: null, 'source_fingerprint' => $fingerprint, 'created_by' => $by?->id, 'updated_by' => $by?->id,
                ] + FtthElement::derived('Polygon', $geometry));
                $s['created']++;
            }
        }

        // Centro del mapa: el del portal anterior, si aquí nunca se ajustó
        $settings = FtthSetting::current();
        if (! $settings->updated_by && Schema::connection('legacy')->hasTable('ftth_map_settings')
            && ($old = $this->db()->table('ftth_map_settings')->first()) && is_numeric($old->default_lat) && is_numeric($old->default_lng)) {
            $settings->fill(['center_lat' => (float) $old->default_lat, 'center_lng' => (float) $old->default_lng,
                'zoom' => max(3, min(19, (int) ($old->default_zoom ?: 13)))])->save();
        }

        return $s;
    }

    /** Tipo nuevo a partir del portal anterior: «SLA0104» y «Terminales» son NAP; «M», «MD», «MANGA» son mufas. */
    public static function ftthType(string $asset, string $name, array $folders, string $icon, string $g): string
    {
        $map = ['fiber_cable' => 'cable', 'coverage_area' => 'cobertura', 'nap' => 'nap', 'olt' => 'olt', 'splice' => 'mufa', 'splitter' => 'splitter', 'pole' => 'poste'];
        if (isset($map[$asset]) && in_array(FtthElement::geometryFor($map[$asset]), [$g, null], true)) {
            return $map[$asset];
        }
        if ($g !== 'Point') {
            return $g === 'Polygon' ? 'cobertura' : 'cable';
        }
        $n = Str::upper(Str::ascii($name));
        if (preg_match('/^SLA\s*\d/', $n) || preg_match('/TERMINAL/i', $icon) || preg_grep('/^terminal(es)?$/i', $folders)) {
            return 'nap';
        }
        if (preg_match('/^(M|MD|MANGA|MUFA)\b/', $n)) {
            return 'mufa';
        }

        return KmlImporter::guessType($name, $folders, 'Point');
    }

    /* ------------------------------ vehículos ------------------------------ */

    /** @return array<string, int> */
    private function vehicles(?User $by): array
    {
        $s = ['created' => 0, 'skipped' => 0, 'assigned' => 0, 'fuel' => 0];
        if (! Schema::connection('legacy')->hasTable('vehicles')) {
            return $s;
        }
        $assignments = Schema::connection('legacy')->hasTable('kn241_vehicle_assignments')
            ? $this->db()->table('kn241_vehicle_assignments')->orderBy('assigned_at')->get()->groupBy('vehicle_id') : collect();
        $fuel = Schema::connection('legacy')->hasTable('vehicle_fuel_entries')
            ? $this->db()->table('vehicle_fuel_entries')->orderBy('filled_at')->get()->groupBy('vehicle_id') : collect();

        foreach ($this->db()->table('vehicles')->orderBy('id')->get() as $old) {
            $plate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $old->plate));
            $vehicle = Vehicle::where('legacy_id', $old->id)->first()
                ?? ($plate !== '' ? Vehicle::whereRaw("REPLACE(REPLACE(UPPER(plate), '-', ''), ' ', '') = ?", [$plate])->first() : null);
            if ($vehicle) {
                $vehicle->legacy_id ??= $old->id;
                $vehicle->save();
                $s['skipped']++;
            } else {
                $code = mb_strtoupper(mb_substr(trim((string) $old->code), 0, 20));
                if ($code === '' || Vehicle::where('code', $code)->exists()) {
                    $code = Vehicle::nextCode();
                }
                $maxKm = (int) collect($fuel->get($old->id, []))->max('odometer_km');
                $text = mb_strtolower($old->make.' '.$old->model.' '.$old->description);
                $vehicle = Vehicle::create([
                    'code' => $code, 'plate' => $plate ?: $code, 'brand' => Str::title(mb_strtolower(trim((string) $old->make))) ?: 'Sin marca',
                    'model' => trim((string) $old->model) ? Str::title(mb_strtolower(trim((string) $old->model))) : null,
                    'year' => is_numeric($old->year) ? (int) $old->year : null,
                    'kind' => match (true) {
                        (bool) preg_match('/moto|scooter|pasola/', $text) => 'moto',
                        (bool) preg_match('/cami[oó]n\b|truck/', $text) => 'camion',
                        (bool) preg_match('/hijet|cargo|pick|hilux|d-max|frontier|santa fe|tucson|suv|van|camioneta/', $text) => 'camioneta',
                        default => 'carro',
                    },
                    'odometer_km' => max((int) $old->initial_odometer_km, $maxKm), 'status' => (int) $old->is_active === 1 ? 'active' : 'inactive',
                    'notes' => trim(($old->description ? $old->description."\n" : '').'Código en el portal anterior: '.$old->code), 'legacy_id' => $old->id,
                ]);
                $s['created']++;

                // Asignación: la más reciente de ese vehículo, al empleado del usuario migrado
                $last = collect($assignments->get($old->id, []))->last();
                $employeeId = $last ? User::where('legacy_user_id', $last->user_id)->value('employee_id') : null;
                if ($employeeId) {
                    $vehicle->forceFill(['assigned_employee_id' => $employeeId, 'assigned_at' => $last->assigned_at])->save();
                    VehicleAssignment::create(['vehicle_id' => $vehicle->id, 'employee_id' => $employeeId, 'user_id' => $by?->id,
                        'from_at' => $last->assigned_at ?: now(), 'odometer_start' => $vehicle->odometer_km, 'note' => 'Asignación del portal anterior']);
                    $s['assigned']++;
                }
            }

            // Cargas de combustible (históricas: aprobadas y marcadas para que no vuelvan a contabilizarse en el SICF)
            foreach ($fuel->get($old->id, []) as $f) {
                if (FuelLoad::withTrashed()->where('legacy_id', $f->id)->exists()) {
                    continue;
                }
                FuelLoad::create([
                    'vehicle_id' => $vehicle->id, 'loaded_at' => $f->filled_at, 'odometer_km' => (int) $f->odometer_km,
                    'gallons' => (float) $f->gallons, 'amount' => (float) $f->total_cost, 'station' => $f->vendor_name ? mb_substr($f->vendor_name, 0, 120) : null,
                    'payment' => 'efectivo', 'status' => 'approved', 'reviewed_at' => $f->created_at ?? now(),
                    'review_note' => mb_substr('Importada del portal anterior'.($f->ncf ? ' · NCF '.$f->ncf : ''), 0, 500),
                    'sicf_reference' => 'PORTAL-ANTERIOR', 'sicf_synced_at' => now(), 'legacy_id' => $f->id,
                ]);
                $s['fuel']++;
            }
        }

        return $s;
    }

    /* ------------------------------ biblioteca ------------------------------ */

    /** @return array<string, int> */
    private function documents(?User $by): array
    {
        $s = ['created' => 0, 'skipped' => 0];
        if (! Schema::connection('legacy')->hasTable('kn_documents')) {
            return $s;
        }
        foreach ($this->db()->table('kn_documents')->whereNull('deleted_at')->orderBy('id')->get() as $old) {
            if (LibraryDocument::where('legacy_id', $old->id)->exists()) {
                $s['skipped']++;

                continue;
            }
            $code = trim((string) $old->code) !== '' ? mb_strtoupper(mb_substr(trim($old->code), 0, 60)) : null;
            if ($code && LibraryDocument::where('code', $code)->exists()) {
                $code = null;
            }
            // El archivo está en HostGator: queda «Falta el archivo» hasta que se suba aquí
            LibraryDocument::create([
                'title' => mb_substr(trim((string) $old->title), 0, 190), 'code' => $code, 'category' => mb_substr(trim((string) $old->category) ?: 'Otros', 0, 80),
                'version' => 0, 'audience' => (int) $old->restricted === 1 ? 'roles' : 'all',
                'roles' => (int) $old->restricted === 1 ? ['superusuario', 'gerente'] : null,
                'requires_ack' => false, 'status' => 'missing_file', 'legacy_id' => $old->id,
                'description' => 'Del portal anterior (versión '.$old->version.'). Suba el archivo para publicarlo.',
                'created_by' => $by?->id, 'updated_by' => $by?->id,
            ]);
            $s['created']++;
        }

        return $s;
    }

    /* ------------------------------ cierres diarios ------------------------------ */

    /**
     * 2.14 · Los cierres del portal anterior, para consultarlos en los reportes. Quedan marcados como ya cargados en el SICF
     * por archivo (PORTAL-ANTERIOR) y la API no los ofrece: el SICF los recibe por Tesorería → Cierres de caja.
     *
     * @return array<string, int>
     */
    private function closings(?User $by): array
    {
        $s = ['created' => 0, 'skipped' => 0];
        if (! Schema::connection('legacy')->hasTable('portal_daily_closings')) {
            return $s;
        }
        $users = User::whereNotNull('legacy_user_id')->pluck('id', 'legacy_user_id');
        $fallback = $by?->id ?? User::whereHas('roles', fn ($q) => $q->where('slug', User::SUPERUSER_ROLE))->orderBy('id')->value('id');
        if (! $fallback) {
            return $s;
        }
        foreach ($this->db()->table('portal_daily_closings')->orderBy('report_date')->get() as $old) {
            if (DailyClosing::where('legacy_id', $old->id)->orWhere('report_date', $old->report_date)->exists()) {
                $s['skipped']++;

                continue;
            }
            $closed = (string) $old->status === 'closed';
            $row = ['report_date' => $old->report_date, 'notes' => $old->notes ?: null, 'status' => $closed ? 'closed' : 'draft', 'version' => $closed ? 1 : 0,
                'created_by' => $users[$old->created_by] ?? $fallback, 'updated_by' => $users[$old->updated_by] ?? $fallback,
                'closed_by' => $closed ? ($users[$old->closed_by] ?? $fallback) : null, 'closed_at' => $closed ? $old->closed_at : null,
                'sicf_reference' => 'PORTAL-ANTERIOR', 'sicf_version' => $closed ? 1 : null, 'legacy_id' => $old->id];
            foreach (array_merge(DailyClosing::MONEY, DailyClosing::TICKETS) as $f) {
                $row[$f] = $old->{$f} ?? 0;
            }
            DailyClosing::create($row);
            $s['created']++;
        }

        return $s;
    }

    private static function clean(string $v): string
    {
        // Sin espacios invisibles (Google Earth suele dejar ​ en los nombres)
        return trim(preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $v));
    }
}
